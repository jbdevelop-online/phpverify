<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Contract\Data\FrameTargetData;
use PHPVerify\Generation\Data\LiteralsData;
use PHPVerify\Generation\Data\MaterialData;
use PHPVerify\Generation\Data\SetupMethodData;
use PHPVerify\Project\Data\VerifiedDeclarationData;
use PHPVerify\Project\Data\VerifiedProjectData;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationStatus;

/**
 * Lists the verified methods of a class that may bring its objects into other states.
 */
final readonly class SetupMethodReader
{
    /**
     * @param SourceVerifier $verifier Explores verified methods.
     * @param ContractReader $contracts Tells which methods may change their object.
     * @param LiteralReader $literals Reads the literals of methods.
     */
    public function __construct(private SourceVerifier $verifier, private ContractReader $contracts, private LiteralReader $literals) {}

    /**
     * Explores the public methods that may change their object.
     *
     * @param ObjectType $type Class.
     * @param LiteralsData $literals Literals of the function the objects are for.
     * @param VerifiedProjectData $project Verified project.
     * @param \Closure(list<TypeInterface>, LiteralsData): MaterialData $arguments Provides the objects methods are given.
     * @param VerifiedDeclarationData|null $exact Method that is not verified but whose paths are exact, so that the states after it are certain too; null for none.
     * @return array{list<SetupMethodData>, list<string>, bool} Methods in declaration order, why others are not used, and whether that is final.
     */
    public function methods(ObjectType $type, LiteralsData $literals, VerifiedProjectData $project, \Closure $arguments, ?VerifiedDeclarationData $exact): array
    {
        $methods = $notes = [];
        $complete = true;
        foreach ($type->model()->allMethods() as $method) {
            $declaration = $project->declaration($method);
            if ($declaration === null || !$method->isPublic() || $method->isStatic() || !$this->changesReceiver($method)) {
                continue;
            }
            $name = "{$type->name()}::{$method->name->toString()}()";
            if ($declaration->result->status !== VerificationStatus::Verified && $declaration !== $exact) {
                $notes[] = "States after {$name} were not explored: it is not verified.";
                $complete = false;
                continue;
            }
            try {
                $exploration = $declaration === $exact ? $this->verifier->exploreUnverified($declaration, $project)->modelled() : $this->verifier->explore($declaration, $project);
                $parameters = array_diff_key($exploration->signature->parameters, ['this' => true]);
                $material = $arguments(
                    array_values(array_map(static fn (ExpressionData $parameter): TypeInterface => $parameter->sort, $parameters)),
                    $literals->with($this->literals->read($method, $project->scope->classes())),
                );
                $complete = $complete && $material->complete;
                $notes = [...$notes, ...array_map(static fn (string $obstacle): string => "States after {$name} may be missing. {$obstacle}", array_values($material->obstacles))];
                $methods[] = new SetupMethodData($method, $exploration, $material);
            } catch (UnsupportedException $exception) {
                $notes[] = "States after {$name} were not explored: {$exception->getMessage()}";
            }
        }

        return [$methods, $notes, $complete];
    }

    /**
     * Tells whether a method's contract permits it to change the object it is called on.
     *
     * @param Stmt\ClassMethod $method Method.
     * @return bool False for constructors too.
     */
    private function changesReceiver(Stmt\ClassMethod $method): bool
    {
        return $method->name->toLowerString() !== '__construct'
            && array_filter($this->contracts->read($method)->modifies, static fn (FrameTargetData $target): bool => $target->variable === 'this') !== [];
    }
}
