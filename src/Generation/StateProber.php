<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Enum\VisibilityEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Type\VoidType;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Contract\Data\FrameTargetData;
use PHPVerify\Generation\Data\ProbeData;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Project\Data\VerifiedDeclarationData;
use PHPVerify\Project\Data\VerifiedProjectData;
use PHPVerify\SourceVerifier;
use PHPVerify\Verification\Data\ExplorationData;
use PHPVerify\VerificationStatus;

/**
 * Finds what a test can observe after a call as any other code can: public properties, and verified query methods.
 *
 * Observed are the objects the contract permits the call to change and the one it returns or creates. Each observation
 * is explored as code that makes the call and then reads the state, in which calls stand for their contracts.
 */
final readonly class StateProber
{
    private const string RESULT = 'result';

    /** Name of a variable that no parameter has, since PHP code cannot write it. */
    private const string BEFORE = 'before the call';

    /** Properties followed from an observed object, the last one read included. */
    private const int DEPTH = 2;

    /**
     * @param SourceVerifier $verifier Explores verified declarations and probes.
     * @param ContractReader $contracts Reads what a call may change.
     * @param RepetitionGuard $repetitions Recognizes queries that may run for too long.
     * @param GenerationLimitsPolicy $limits Most observations.
     */
    public function __construct(
        private SourceVerifier $verifier,
        private ContractReader $contracts,
        private RepetitionGuard $repetitions,
        private GenerationLimitsPolicy $limits,
    ) {}

    /**
     * Explores the observations after a call.
     *
     * @param VerifiedDeclarationData $declaration Declaration of $project to call.
     * @param VerifiedProjectData $project Verified project.
     * @param ExplorationData $exploration Its exploration.
     * @param string|null $exception Class of the exception that ends the call, or null when it returns.
     * @return array{list<ProbeData>, bool} Probes in a reproducible order, and whether the limit left some out.
     */
    public function probes(VerifiedDeclarationData $declaration, VerifiedProjectData $project, ExplorationData $exploration, ?string $exception): array
    {
        return $this->explore($declaration, $project, $this->observations($declaration, $project, $exploration, $exception === null), fn (Expr $expression): array => $this->body($declaration, $exploration, $expression, $exception));
    }

    /**
     * Explores for each observation whether it differs before and after a call that returns.
     *
     * @param VerifiedDeclarationData $declaration Declaration of $project to call.
     * @param VerifiedProjectData $project Verified project.
     * @param ExplorationData $exploration Its exploration.
     * @return list<ProbeData> The observations, each with paths returning whether it differs, in a reproducible order.
     */
    public function changes(VerifiedDeclarationData $declaration, VerifiedProjectData $project, ExplorationData $exploration): array
    {
        return $this->explore($declaration, $project, $this->observations($declaration, $project, $exploration, false), fn (Expr $expression): array => [
            new Stmt\Expression(new Expr\Assign(new Variable(self::BEFORE), $expression)),
            ...$this->body($declaration, $exploration, new NotIdentical(new Variable(self::BEFORE), $expression), null),
        ], SortEnum::Bool)[0];
    }

    /**
     * Explores observations as code around the call.
     *
     * @param VerifiedDeclarationData $declaration Declaration of $project to call.
     * @param VerifiedProjectData $project Verified project.
     * @param iterable<array{Expr, TypeInterface}> $observations Expressions and their types.
     * @param \Closure(Expr): list<Stmt> $code Writes the code that makes the call and returns something about an observation.
     * @param TypeInterface|null $returned Type of what the code returns, or null when that is the observation itself.
     * @return array{list<ProbeData>, bool} Probes in the same order, and whether the limit left some out.
     */
    private function explore(VerifiedDeclarationData $declaration, VerifiedProjectData $project, iterable $observations, \Closure $code, ?TypeInterface $returned = null): array
    {
        $probes = [];
        foreach ($observations as [$expression, $type]) {
            $probe = new Stmt\Function_('probe', ['params' => $declaration->function->params, 'stmts' => $code($expression)]);
            try {
                $explored = $this->verifier->probe($declaration, $project, $probe, $returned ?? $type);
            } catch (UnsupportedException) {
                continue;
            }
            if (count($probes) >= $this->limits->maxObservations()) {
                return [$probes, true];
            }
            $probes[] = new ProbeData($expression, $returned ?? $type, $explored);
        }

        return [$probes, false];
    }

    /**
     * Writes the call followed by the observation.
     *
     * @param VerifiedDeclarationData $declaration Declaration to call.
     * @param ExplorationData $exploration Its exploration.
     * @param Expr $expression Observation.
     * @param string|null $exception Class of the exception that ends the call, or null when it returns.
     * @return list<Stmt> Statements, returning the observed value only where the call ends that way.
     */
    private function body(VerifiedDeclarationData $declaration, ExplorationData $exploration, Expr $expression, ?string $exception): array
    {
        $call = $this->call($declaration, $exploration);
        $observation = new Stmt\Return_($expression);

        return match (true) {
            $exception !== null => [
                new Stmt\TryCatch([new Stmt\Expression($call)], [new Stmt\Catch_([new FullyQualified($exception)], null, [$observation])]),
                new Stmt\Expression(new Expr\Throw_(new Expr\New_(new FullyQualified(\LogicException::class)))),
            ],
            $exploration->constructed === null && $exploration->signature->returnSort instanceof VoidType => [new Stmt\Expression($call), $observation],
            default => [new Stmt\Expression(new Expr\Assign(new Variable(self::RESULT), $call)), $observation],
        };
    }

    /**
     * Writes the call of a declaration with its own parameters.
     *
     * @param VerifiedDeclarationData $declaration Declaration.
     * @param ExplorationData $exploration Its exploration.
     * @return Expr Call.
     */
    private function call(VerifiedDeclarationData $declaration, ExplorationData $exploration): Expr
    {
        $function = $declaration->function;
        $parameters = $exploration->signature->parameters;
        $arguments = array_map(static fn (string $name): Arg => new Arg(new Variable($name)), array_keys(array_diff_key($parameters, ['this' => true])));
        $class = new FullyQualified($declaration->class?->namespacedName?->toString() ?? 'none');

        return match (true) {
            $function instanceof Stmt\Function_ => new Expr\FuncCall(new FullyQualified((string) $function->namespacedName?->toString()), $arguments),
            $exploration->constructed !== null => new Expr\New_($class, $arguments),
            isset($parameters['this']) => new MethodCall(new Variable('this'), $function->name, $arguments),
            default => new Expr\StaticCall($class, $function->name, $arguments),
        };
    }

    /**
     * Lists the observations after a call.
     *
     * @param VerifiedDeclarationData $declaration Declaration to call.
     * @param VerifiedProjectData $project Verified project.
     * @param ExplorationData $exploration Its exploration.
     * @param bool $returns Whether the call returns.
     * @return iterable<array{Expr, TypeInterface}> Expressions and their types.
     */
    private function observations(VerifiedDeclarationData $declaration, VerifiedProjectData $project, ExplorationData $exploration, bool $returns): iterable
    {
        $given = array_filter($exploration->signature->parameters, static fn (ExpressionData $parameter): bool => ObjectType::of($parameter->sort) !== null);
        $result = $returns ? ObjectType::of($exploration->constructed->sort ?? $exploration->signature->returnSort) : null;
        if ($result !== null) {
            yield from $exploration->constructed === null ? $this->identities(new Variable(self::RESULT), $result, $given) : [];
            yield from $this->object(new Variable(self::RESULT), $result, $given, $declaration, $project, self::DEPTH);
        }
        $changed = array_flip(array_map(static fn (FrameTargetData $target): string => $target->variable, $this->contracts->read($declaration->function)->modifies));
        foreach (array_intersect_key($given, $changed) as $name => $parameter) {
            yield from $this->object(new Variable($name), ObjectType::of($parameter->sort) ?? throw new \LogicException('Not an object.'), $given, $declaration, $project, self::DEPTH);
        }
    }

    /**
     * Lists what is observed of an object: its own values first, then those of the objects its public properties hold.
     *
     * @param Expr $object Expression denoting the object.
     * @param ObjectType $type Its class.
     * @param array<string, ExpressionData> $given Parameters that are objects.
     * @param VerifiedDeclarationData $declaration Declaration under test, which is no query.
     * @param VerifiedProjectData $project Verified project.
     * @param int $depth Properties that may be followed.
     * @return iterable<array{Expr, TypeInterface}> Expressions and their types.
     */
    private function object(Expr $object, ObjectType $type, array $given, VerifiedDeclarationData $declaration, VerifiedProjectData $project, int $depth): iterable
    {
        $held = [];
        foreach ($type->model()->properties as $property) {
            if ($property->visibility !== VisibilityEnum::Public) {
                continue;
            }
            $read = new PropertyFetch($object, $property->name);
            $class = ObjectType::of($property->type);
            if ($class !== null) {
                $held[] = [$read, $class];
                yield from $this->identities($read, $class, $given);
            }
            if (self::isCompared($property->type)) {
                yield [$read, $property->type];
            }
        }
        foreach ($type->model()->allMethods() as $method) {
            $returned = $method === $declaration->function ? null : $this->query($method, $project);
            if ($returned !== null) {
                yield [new MethodCall($object, $method->name), $returned];
            }
        }
        foreach ($depth > 1 ? $held : [] as [$read, $class]) {
            yield from $this->object($read, $class, $given, $declaration, $project, $depth - 1);
        }
    }

    /**
     * Lists the comparisons of an object with those the call was given.
     *
     * @param Expr $object Expression denoting the object.
     * @param ObjectType $type Its class.
     * @param array<string, ExpressionData> $given Parameters that are objects.
     * @return iterable<array{Expr, TypeInterface}> Expressions and their types.
     */
    private function identities(Expr $object, ObjectType $type, array $given): iterable
    {
        foreach ($given as $name => $parameter) {
            if (ObjectType::of($parameter->sort)?->equals($type) === true) {
                yield [new Identical($object, new Variable($name)), SortEnum::Bool];
            }
        }
    }

    /**
     * Returns the result type of a method that observes its object: public, verified, without arguments, changing and
     * throwing nothing.
     *
     * @param Stmt\ClassMethod $method Method.
     * @param VerifiedProjectData $project Verified project.
     * @return TypeInterface|null Type, or null for other methods.
     */
    private function query(Stmt\ClassMethod $method, VerifiedProjectData $project): ?TypeInterface
    {
        $declaration = $project->declaration($method);
        if ($declaration?->result->status !== VerificationStatus::Verified || !$method->isPublic() || $method->isStatic() || $method->params !== [] || $method->name->toLowerString() === '__construct') {
            return null;
        }
        $contracts = $this->contracts->read($method);
        if ($contracts->modifies !== [] || $contracts->throws !== [] || $this->repetitions->hasLoop($method, $project->scope)) {
            return null;
        }
        try {
            $type = $this->verifier->explore($declaration, $project)->signature->returnSort;
        } catch (UnsupportedException) {
            return null;
        }

        return self::isCompared($type) ? $type : null;
    }

    /**
     * Tells whether values of a type can be compared; objects are compared by their state instead.
     *
     * @param TypeInterface $type Type.
     * @return bool True unless there is no value or it is always an object.
     */
    private static function isCompared(TypeInterface $type): bool
    {
        return !$type instanceof VoidType && !$type instanceof ObjectType;
    }
}
