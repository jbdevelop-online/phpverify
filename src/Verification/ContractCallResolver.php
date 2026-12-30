<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Call\ObjectCallResolverInterface;
use PHPVerify\Analysis\Call\QueryResolverInterface;
use PHPVerify\Analysis\Compiler\NameScope;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\QueryScope;
use PHPVerify\Analysis\Compiler\Rule\PropertyFetchRule;
use PHPVerify\Analysis\Data\CallExceptionData;
use PHPVerify\Analysis\Data\CallInstanceData;
use PHPVerify\Analysis\Data\ClassModelData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\FrameData;
use PHPVerify\Analysis\Data\FrameEntryData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\SymbolicSizeBudget;
use PHPVerify\Analysis\Heap\FrameResolver;
use PHPVerify\Analysis\Heap\HeapScope;
use PHPVerify\Analysis\Policy\FunctionCallPolicy;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\EnumType;
use PHPVerify\Analysis\Type\NullType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\ThrowableType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Type\VoidType;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Contract\Data\ContractExpressionData;
use PHPVerify\Contract\Data\SignatureData;
use PHPVerify\Contract\Data\ThrowsClauseData;
use PHPVerify\Contract\FunctionNameResolver;
use PHPVerify\Contract\SignatureReader;
use PHPVerify\Verification\Data\ExceptionalOutcomeData;
use PHPVerify\VerificationStatus;

/**
 * Abstracts each call of one function body by the contract of a callee verified in the same run.
 *
 * The callee's preconditions, instantiated with the arguments, must be established by the caller. The
 * result is a fresh solver constant within the callee's return type, assumed to satisfy its postconditions.
 * A callee that is not verified, or whose verification is still in progress (recursion), is unsupported.
 *
 * Creating an object allocates a reference distinct from every existing object, then applies the verified
 * constructor's contract to an object whose properties are all initialized; a class without a constructor
 * starts from its property defaults.
 *
 * A query in a contract is not abstracted: it stands for the value the verified contract of its method defines.
 */
final class ContractCallResolver implements ObjectCallResolverInterface, QueryResolverInterface
{
    /** @var array<string, string> */
    private array $symbols = [];

    private bool $abstracted = false;

    /**
     * @param VerificationScope $scope Declarations and results of the source.
     * @param Stmt\Function_|Stmt\ClassMethod $caller Function whose body is analysed.
     * @param SignatureReader $signatures Reader of callee signatures and owner of symbol names.
     * @param ContractReader $contracts Reader of callee contracts.
     * @param IntegerSemanticsInterface $integers Program integer semantics defining the result domain.
     * @param \Closure(list<ContractExpressionData>, array<string, ExpressionData>): ExpressionData $clauses Compiles the conjunction of contract expressions in a scope.
     * @param HeapScope $heaps Heap services the contracts read object state through.
     * @param \Closure(Expr): ExpressionData $constant Compiles a constant expression, such as a property default.
     * @param SymbolicSizeBudget $size Budget charged for what the calls add to object state.
     * @param NameScope $names Names the caller may use.
     * @param FunctionCallPolicy $positional Policy deciding whether arguments bind by position.
     * @param QueryScope $queries Queries contracts may call, told whose contract is compiled.
     */
    public function __construct(
        private readonly VerificationScope $scope,
        private readonly Stmt\Function_|Stmt\ClassMethod $caller,
        private readonly SignatureReader $signatures,
        private readonly ContractReader $contracts,
        private readonly IntegerSemanticsInterface $integers,
        private readonly \Closure $clauses,
        private readonly HeapScope $heaps,
        private readonly \Closure $constant,
        private readonly FrameResolver $frames = new FrameResolver(),
        private readonly ?InvariantChecker $invariants = null,
        private readonly SymbolicSizeBudget $size = new SymbolicSizeBudget(),
        private readonly NameScope $names = new NameScope(),
        private readonly FunctionCallPolicy $positional = new FunctionCallPolicy(),
        private readonly QueryScope $queries = new QueryScope(),
    ) {}

    /**
     * Builds the condition that every object in a list satisfies its class invariants in an object state.
     *
     * @param list<ExpressionData> $values Values of any type.
     * @param HeapData $heap Object state.
     * @param string $path Path condition.
     * @return string Boolean SMT term; true without an invariant checker.
     */
    private function invariantsOf(array $values, HeapData $heap, string $path): string
    {
        $checker = $this->invariants;

        return $checker === null ? SmtBuilder::true() : SmtBuilder::and(...array_map(static fn (ExpressionData $value): string => $checker->holds($value, $heap, $path), $values));
    }

    /**
     * Builds what a verified instance method establishes about the change of its receiver where the call ends: that the
     * transitions of its class permit it. Those of other objects the call received are not established, since the callee
     * may have changed them by several calls.
     *
     * @param array<string, ExpressionData> $scope Callee parameters, and `this` for instance methods.
     * @param HeapData $after Object state after the call, whose entry state is the one at the call.
     * @param string $path Path condition.
     * @return string Boolean SMT term; true without a receiver or an invariant checker.
     */
    private function transitionOf(array $scope, HeapData $after, string $path): string
    {
        $receiver = $scope['this'] ?? null;

        return $receiver === null || $this->invariants === null ? SmtBuilder::true() : SmtBuilder::and(...array_values($this->invariants->transitions($receiver, $after, $path)));
    }

    /** @inheritDoc */
    public function instantiateIn(Expr $call, array $arguments, SymbolicStateData $state): CallInstanceData
    {
        return $this->builtin($call, $arguments)
            ?? match (true) {
                $call instanceof Expr\New_ => $this->construct($call, $arguments, $state),
                self::callsParent($call) && $call->name instanceof Node\Identifier && $call->name->toLowerString() === '__construct' => $this->constructParent($arguments, $state),
                default => $this->invoke($call, $arguments, $state),
            };
    }

    /**
     * Calls a verified function or method on object state: the callee may change only its declared targets,
     * resolved with the identities of the arguments at the call, and objects it creates.
     *
     * @param Expr $call Function, static or instance method call.
     * @param list<ExpressionData> $arguments Evaluated operands: the receiver of an instance method call, then the arguments.
     * @param SymbolicStateData $state Caller state before the call.
     * @return CallInstanceData Precondition, result, contract, heap after the call and the caller's permission for its changes.
     * @throws UnsupportedException For unresolved callees, unverified contracts or mismatched arguments.
     */
    private function invoke(Expr $call, array $arguments, SymbolicStateData $state): CallInstanceData
    {
        $before = ($state->heap ?? throw new \LogicException('No heap.'))->asEntry();
        [$callee, $receiver, $arguments] = match (true) {
            $call instanceof Expr\MethodCall => $this->method($call, $arguments, $this->caller),
            self::callsParent($call) => $this->parentMethod($call, $arguments, $state),
            default => [$this->callee($call), null, $arguments],
        };
        $name = $this->scope->result($callee)?->name ?? $callee->name->toString();
        $signature = $this->signatures->readDeclaration($callee, $this->integers);
        $contracts = $this->contracts->read($callee);
        $scope = $this->parameters($signature, $arguments, $name);
        $object = $receiver === null ? null : PropertyFetchRule::reference($receiver)->withoutSafety();
        $bound = $object === null ? $scope : [...$scope, 'this' => $this->declaredReceiver($object, $callee)];
        $requires = $this->heaps->within($before, fn (): ExpressionData => $this->contract($callee, $contracts->requires, $bound), $state->path);
        $frame = $this->frames->resolve($contracts->modifies, $bound, $before->next);
        [$after, $changed] = $this->observable($frame, $signature) ? $this->effects($frame, $before) : [$before, SmtBuilder::true()];
        $result = $this->result($signature);
        $ensures = $this->heaps->within($after, fn (): ExpressionData => $this->contract($callee, $contracts->ensures, $signature->withResult($bound, $this->signatures->naming()->resultVariable(), $result)), $state->path);
        $present = $receiver === null ? SmtBuilder::true() : SmtBuilder::not($receiver->sort->nullness($receiver->term));
        $passed = $object === null ? array_values($scope) : [...array_values($scope), $object];

        return new CallInstanceData(
            SmtBuilder::and($present, $signature->refinement($scope), $requires->safe, $requires->term),
            $result,
            SmtBuilder::and($changed, $this->heaps->valueFacts($result, $after, $this->integers), $signature->returnRefinement($result->term), $ensures->safe, $ensures->term, $this->invariantsOf([...$passed, $result], $after, $state->path), $this->transitionOf($bound, $after, $state->path)),
            $this->exceptions($callee, $contracts->throws, $bound, $frame, $before, $state, $passed),
            $after->withEntry($state->heap),
            SmtBuilder::and(...array_map(fn (FrameEntryData $entry): string => $this->permits($entry), $frame->entries)),
            $this->invariantsOf($passed, $before, $state->path),
        );
    }

    /**
     * Compiles contract expressions of a declaration, whose queries may call what the declaration may call.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $owner Declaration the expressions belong to.
     * @param list<ContractExpressionData> $expressions Contract expressions.
     * @param array<string, ExpressionData> $scope Variables visible to them.
     * @return ExpressionData Conjunction.
     * @throws UnsupportedException When an expression is unsupported.
     */
    private function contract(Stmt\Function_|Stmt\ClassMethod $owner, array $expressions, array $scope): ExpressionData
    {
        return $this->queries->ownedBy($owner, fn (): ExpressionData => ($this->clauses)($expressions, $scope));
    }

    /**
     * Returns the value a verified method without effects returns, by its postcondition `$result === E`: E with the
     * parameters and the receiver of the call, read in the current object state, which is also the method's entry state.
     *
     * The value is safe only where everything the method's verification assumed holds, so that nothing is concluded from
     * the query that was not proven: its precondition, the parameter types, existing objects, and class invariants of
     * the receiver and the objects passed, which the caller must establish without the query.
     *
     * @inheritDoc
     */
    public function query(Expr\MethodCall $call, array $operands, ExpressionCompiler $compiler): ExpressionData
    {
        $heap = ($this->heaps->current() ?? throw new UnsupportedException('Unsupported call in a contract: object state is not available here.'))->asEntry();
        if (!$this->positional->bindsByPosition($call)) {
            throw new UnsupportedException('Unsupported call in a contract: its arguments must be plain and positional.');
        }

        [$method, $receiver, $arguments] = $this->method($call, $operands, $this->queries->owner() ?? $this->caller);
        $name = $method->name->toString();
        $signature = $this->signatures->readDeclaration($method, $this->integers);
        $value = $this->returnedValue($method, $signature);
        $object = PropertyFetchRule::reference($receiver);
        $parameters = $this->parameters($signature, $arguments, $name);
        $bound = [...array_map(static fn (ExpressionData $parameter): ExpressionData => $parameter->withoutSafety(), $parameters), 'this' => $this->declaredReceiver($object->withoutSafety(), $method)];
        $path = $this->heaps->path();
        $requires = $this->heaps->within($heap, fn (): ExpressionData => $this->contract($method, $this->contracts->read($method)->requires, $bound), $path);
        $returned = $this->heaps->within($heap, fn (): ExpressionData => $this->queries->ownedBy($method, static fn (): ExpressionData => $compiler->compileSideEffectFree($value, $bound)), $path)->convertTo($signature->returnSort);
        $typed = array_map(fn (ExpressionData $argument): string => SmtBuilder::and($argument->sort->domain($argument->term, $this->integers), self::exists($argument, $heap)), array_values($bound));
        $result = $returned->withSafety(SmtBuilder::and(
            $object->safe,
            ...array_map(static fn (ExpressionData $parameter): string => $parameter->safe, array_values($parameters)),
            ...[...$typed, $signature->refinement($bound), $requires->safe, $requires->term, $this->invariantsOf([...array_values($bound), $object->withoutSafety()], $heap, $path)],
        ));
        $this->size->reserve($result->term, $result->safe);

        return $result;
    }

    /**
     * Builds the condition that a value, if an object, exists in an object state, unlike one created after the entry
     * state `old()` reads.
     *
     * @param ExpressionData $value Value of any type.
     * @param HeapData $heap Object state.
     * @return string Boolean SMT term; true for null and values that are not object references.
     */
    private static function exists(ExpressionData $value, HeapData $heap): string
    {
        $type = ObjectType::of($value->sort);

        return $type === null ? SmtBuilder::true() : SmtBuilder::or($value->sort->nullness($value->term), $heap->isAllocated($type, $value->withoutNull()->term));
    }

    /**
     * Finds the expression that defines what a method returns.
     *
     * @param Stmt\ClassMethod $method Verified method.
     * @param SignatureData $signature Its signature.
     * @return Expr Expression over its parameters and `$this`.
     * @throws UnsupportedException When the method may have effects or throw, returns objects or arrays, or has no postcondition of the form `$result === E`.
     */
    private function returnedValue(Stmt\ClassMethod $method, SignatureData $signature): Expr
    {
        $name = $method->name->toString();
        $contracts = $this->contracts->read($method);
        $type = NullableType::innerOf($signature->returnSort);
        $reason = match (true) {
            $contracts->modifies !== [] => 'declares changes',
            $contracts->throws !== [] => 'may throw',
            !$type instanceof SortEnum && !$type instanceof ByteStringType && !$type instanceof EnumType => 'returns neither a scalar nor an enum',
            default => null,
        };
        if ($reason !== null) {
            throw new UnsupportedException("Unsupported call to {$name}() in a contract: it {$reason}.");
        }

        $isResult = fn (Node $node): bool => $node instanceof Expr\Variable && $node->name === $this->signatures->naming()->resultVariable();
        foreach (array_map($this->contracts->parse(...), $contracts->ensures) as $ensures) {
            if ($ensures instanceof Expr\BinaryOp\Identical && $isResult($ensures->left) && (new NodeFinder())->findFirst([$ensures->right], $isResult) === null) {
                return $ensures->right;
            }
        }

        throw new UnsupportedException("Unsupported call to {$name}() in a contract: it has no postcondition of the form \$result === expression.");
    }

    /**
     * Lists the ways a call on object state may throw: each may have changed the declared targets, and the objects
     * the call received satisfy their class invariants and its receiver the transitions. An object whose constructor throws is not among them.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $callee Called declaration.
     * @param list<ThrowsClauseData> $throws Throws declarations of the callee.
     * @param array<string, ExpressionData> $scope Callee parameters, and `this` for instance methods.
     * @param FrameData $frame Callee frame resolved at the call.
     * @param HeapData $before Heap at the call, as the callee's entry state.
     * @param SymbolicStateData $state Caller state before the call.
     * @return list<CallExceptionData> Outcomes covering every permitted exception.
     * @throws UnsupportedException When a condition is unsupported.
     */
    private function exceptions(Stmt\Function_|Stmt\ClassMethod $callee, array $throws, array $scope, FrameData $frame, HeapData $before, SymbolicStateData $state, array $passed): array
    {
        return array_map(function (ExceptionalOutcomeData $outcome) use ($callee, $scope, $frame, $before, $state, $passed): CallExceptionData {
            [$after, $changed] = $frame->entries === [] ? [$before, SmtBuilder::true()] : $this->effects($frame, $before);
            $ensures = $this->heaps->within($after, fn (): ExpressionData => $this->contract($callee, $outcome->ensures, $scope), $state->path);

            return new CallExceptionData(
                $outcome->exception,
                SmtBuilder::and($changed, $ensures->safe, $ensures->term, $this->invariantsOf($passed, $after, $state->path), $this->transitionOf($scope, $after, $state->path)),
                $after->withEntry($state->heap ?? throw new \LogicException('No heap.')),
            );
        }, $this->outcomes($throws));
    }

    /**
     * Lists the exceptions a callee's Throws declarations permit.
     *
     * @param list<ThrowsClauseData> $throws Throws declarations of the callee.
     * @return list<ExceptionalOutcomeData> Exceptions with the conditions they imply.
     * @throws UnsupportedException When a declared class is not a supported exception.
     */
    private function outcomes(array $throws): array
    {
        return $throws === [] ? [] : (new ExceptionalContract($throws, $this->scope->classes()->throwables(), $this->clauses, $this->heaps))->outcomes();
    }

    /**
     * Resolves an instance method call through the receiver's class or enum. The contract of the method found there
     * holds whichever method runs, because every one that may override it is verified against that contract too.
     *
     * @param Expr\MethodCall $call Instance method call.
     * @param list<ExpressionData> $operands Receiver, then the arguments.
     * @param Stmt\Function_|Stmt\ClassMethod $from Declaration containing the call.
     * @return array{Stmt\ClassMethod, ExpressionData, list<ExpressionData>} Verified method, receiver and arguments.
     * @throws UnsupportedException When the receiver is not an enum case or object of a supported class or the method is not accessible.
     */
    private function method(Expr\MethodCall $call, array $operands, Stmt\Function_|Stmt\ClassMethod $from): array
    {
        $receiver = $operands[0] ?? throw new \LogicException('No receiver.');
        $name = $call->name instanceof Node\Identifier ? $call->name->toString() : '';
        $method = $this->scope->classes()->instanceMethod($receiver->sort, $name, $from instanceof Stmt\ClassMethod ? $this->scope->declarations()->classOf($from) : null);
        $class = $method === null ? null : $this->scope->declarations()->classOf($method);
        if ($method === null || $class === null || !$this->scope->declarations()->accessible($method, $class, $from)) {
            throw new UnsupportedException("Unsupported call to ->{$name}(): the receiver's class must have an accessible instance method of that name in the verified source.");
        }
        foreach ($this->scope->classes()->overriding($receiver->sort, $method) as $overriding) {
            $this->verified($overriding, $this->scope->classes()->receiverType($this->scope->declarations()->classOf($overriding) ?? throw new \LogicException('No class.'))->name() . '::' . $name);
        }
        $name = PropertyFetchRule::reference($receiver)->sort->name() . '::' . $name;

        return [$method->isAbstract() && ObjectType::of($receiver->sort) !== null ? $this->specified($method, $name) : $this->verified($method, $name), $receiver, array_slice($operands, 1)];
    }

    /**
     * Requires an abstract method to have a contract, which its implementations are verified against.
     *
     * @param Stmt\ClassMethod $method Abstract method.
     * @param string $name Method name for messages.
     * @return Stmt\ClassMethod The method.
     * @throws UnsupportedException When it has no contract.
     */
    private function specified(Stmt\ClassMethod $method, string $name): Stmt\ClassMethod
    {
        return $this->contracts->hasContract($method) ? $method : throw new UnsupportedException("Call to {$name}() cannot be verified: {$name} has no contract.");
    }

    /**
     * Tells whether a call names a method through `parent`.
     *
     * @param Expr $call Call.
     * @return bool True for a static call syntax on `parent`.
     */
    private static function callsParent(Expr $call): bool
    {
        return $call instanceof Expr\StaticCall && $call->class instanceof Node\Name && $call->class->toLowerString() === 'parent';
    }

    /**
     * Resolves a call of an inherited method through `parent`, which PHP binds to that method whichever class the object is of.
     *
     * @param Expr $call Call.
     * @param list<ExpressionData> $arguments Arguments.
     * @param SymbolicStateData $state State at the call.
     * @return array{Stmt\ClassMethod, ExpressionData, list<ExpressionData>} Verified method, `$this` and arguments.
     * @throws UnsupportedException When there is no certain, accessible instance method, or the object is being constructed.
     */
    private function parentMethod(Expr $call, array $arguments, SymbolicStateData $state): array
    {
        $name = $call instanceof Expr\StaticCall && $call->name instanceof Node\Identifier ? $call->name->toString() : '';
        $receiver = $state->variables['this'] ?? null;
        $parent = $receiver === null ? null : $this->parentType($receiver);
        $method = $parent === null || !$call instanceof Expr\StaticCall || !$this->positional->bindsByPosition($call) ? null : $this->scope->classes()->instanceMethod($parent, $name);
        $class = $method === null ? null : $this->scope->declarations()->classOf($method);
        if ($receiver === null || $parent === null || $method === null || $class === null || !$this->scope->declarations()->accessible($method, $class, $this->caller)) {
            throw new UnsupportedException("Unsupported call to parent::{$name}(): the verified source must declare the parent class with an accessible instance method of that name.");
        }
        if ($this->heaps->constructing() !== null) {
            throw new UnsupportedException("Unsupported call to parent::{$name}(): the object is still being constructed.");
        }

        return [$this->verified($method, "{$parent->name()}::{$name}"), $receiver, $arguments];
    }

    /**
     * Returns the type `parent` denotes in the code of a class.
     *
     * @param ExpressionData $receiver Value of `$this`.
     * @return ObjectType|null Type, or null without a known parent class.
     */
    private function parentType(ExpressionData $receiver): ?ObjectType
    {
        $type = ObjectType::of($receiver->sort);
        $parent = $type?->model()->parent;

        return $parent === null ? null : $type->as($parent->key);
    }

    /**
     * Returns a receiver as an object of the class declaring the called method, as whose object its contract describes it.
     *
     * @param ExpressionData $receiver Receiver that is not null.
     * @param Stmt\Function_|Stmt\ClassMethod $callee Called method.
     * @return ExpressionData Receiver of that class; an enum case unchanged.
     */
    private function declaredReceiver(ExpressionData $receiver, Stmt\Function_|Stmt\ClassMethod $callee): ExpressionData
    {
        $class = $callee instanceof Stmt\ClassMethod ? $this->scope->declarations()->classOf($callee) : null;
        $type = $class === null ? null : ObjectType::of($receiver->sort)?->as($class);

        return $type === null ? $receiver : $receiver->convertTo($type);
    }

    /**
     * Tells whether a call can change object state its caller observes: a callee that may change no existing object
     * and returns no object or array can only create objects nothing reachable refers to.
     *
     * @param FrameData $frame Callee frame resolved at the call.
     * @param SignatureData $signature Callee signature.
     * @return bool True when the heap after the call must be modelled.
     */
    protected function observable(FrameData $frame, SignatureData $signature): bool
    {
        $returned = NullableType::innerOf($signature->returnSort);

        return $frame->entries !== [] || ObjectType::of($returned) !== null || $returned instanceof ArrayType;
    }

    /**
     * Builds the heap after a call: every declared target may have changed, and the callee may have created objects.
     *
     * @param FrameData $frame Callee frame resolved at the call.
     * @param HeapData $before Heap at the call.
     * @return array{HeapData, string} Heap after the call, and what every execution guarantees about it.
     */
    private function effects(FrameData $frame, HeapData $before): array
    {
        $after = $before->withNext($this->fresh('Int'));
        $facts = [SmtBuilder::apply('>=', $after->next, $before->next)];
        foreach ($frame->entries as $entry) {
            foreach ($entry->properties() as $property) {
                $values = $after->values($property);
                $flags = $after->initialization($property);
                $this->size->reserve($values, $values, $flags, $flags, $flags, $entry->reference, $entry->present);
                $after = $after->withChanged($property, $entry->reference, $entry->present, $this->fresh($property->type->smtSort()), $this->fresh('Bool'));
            }
        }
        foreach ($frame->entries as $entry) {
            $facts[] = SmtBuilder::or(SmtBuilder::not($entry->present), $this->heaps->objectFacts(new ExpressionData($entry->type, $entry->reference), $after));
        }

        return [$after, SmtBuilder::and(...$facts)];
    }

    /**
     * Builds the condition that the caller may change what one callee target covers.
     *
     * @param FrameEntryData $entry Callee target.
     * @return string Boolean SMT term.
     */
    private function permits(FrameEntryData $entry): string
    {
        $covered = $entry->property === null ? [null] : [$entry->property];

        return SmtBuilder::or(SmtBuilder::not($entry->present), ...array_map(fn (?PropertyModelData $property): string => $this->heaps->allows($entry->reference, $property), $covered));
    }

    /** @inheritDoc */
    public function instantiate(Expr $call, array $arguments): CallInstanceData
    {
        $builtin = $this->builtin($call, $arguments);
        if ($builtin !== null) {
            return $builtin;
        }
        if ($call instanceof Expr\New_) {
            throw new UnsupportedException('Unsupported object creation: object state is not available.');
        }

        $callee = $this->callee($call);
        $signature = $this->signatures->read($callee, $this->integers);
        $contracts = $this->contracts->read($callee);
        $name = $this->scope->result($callee)?->name ?? $callee->name->toString();
        $this->assertNoObjects($signature, $name);
        $scope = $this->parameters($signature, $arguments, $name);
        $result = $this->result($signature);
        $requires = $this->contract($callee, $contracts->requires, $scope);
        $ensures = $this->contract($callee, $contracts->ensures, $signature->withResult($scope, $this->signatures->naming()->resultVariable(), $result));

        return new CallInstanceData(
            SmtBuilder::and($signature->refinement($scope), $requires->safe, $requires->term),
            $result,
            SmtBuilder::and($signature->returnSort->domain($result->term, $this->integers), $signature->returnRefinement($result->term), $ensures->safe, $ensures->term),
            array_map(function (ExceptionalOutcomeData $outcome) use ($callee, $scope): CallExceptionData {
                $condition = $this->contract($callee, $outcome->ensures, $scope);

                return new CallExceptionData($outcome->exception, SmtBuilder::and($condition->safe, $condition->term));
            }, $this->outcomes($contracts->throws)),
        );
    }

    /**
     * Creates an object: allocates a fresh reference and applies the constructor's contract.
     *
     * @param Expr\New_ $call Object creation with a class name.
     * @param list<ExpressionData> $arguments Evaluated arguments.
     * @param SymbolicStateData $state Caller state before the creation.
     * @return CallInstanceData Constructor precondition, the new reference, its contract and the heap after construction.
     * @throws UnsupportedException For unsupported classes, inaccessible or unverified constructors, or mismatched arguments.
     */
    private function construct(Expr\New_ $call, array $arguments, SymbolicStateData $state): CallInstanceData
    {
        $heap = $state->heap ?? throw new UnsupportedException('Unsupported object creation: object state is not available.');
        $type = $this->scope->classes()->objectType($call->class instanceof Node\Name ? $call->class : throw new UnsupportedException('Unsupported object creation of a dynamic or anonymous class.'));
        $class = $type->model();
        $this->heaps->touch($class);
        if ($class->declaration->isAbstract()) {
            throw new UnsupportedException("Unsupported creation: {$class->name} is abstract.");
        }
        $constructor = $this->scope->constructor($class) ?? throw new UnsupportedException("Unsupported creation: the constructor {$class->name} inherits is private or not certain.");
        if (!$this->scope->declarations()->accessible($constructor, $type->key, $this->caller)) {
            throw new UnsupportedException("Unsupported creation: {$class->name}::__construct() is " . ($constructor->isPrivate() ? 'private' : 'protected') . ' and not accessible here.');
        }

        return $this->inheritedConstructor($class) === null
            ? $this->defaultConstruct($type, $arguments, $heap)
            : $this->contractConstruct($type, $this->verified($constructor, $class->name . '::__construct'), $arguments, $state, $heap);
    }

    /**
     * Applies a call whose behaviour PHP defines exactly, without a contract.
     *
     * @param Expr $call Call node.
     * @param list<ExpressionData> $arguments Evaluated arguments.
     * @return CallInstanceData|null Exact call without effects on object state; null for calls of declared code.
     * @throws UnsupportedException For arguments PHP rejects or converts.
     */
    private function builtin(Expr $call, array $arguments): ?CallInstanceData
    {
        return $this->exception($call, $arguments) ?? $this->enumFrom($call, $arguments);
    }

    /**
     * Converts a backing value to its case, as `from()` of a backed enum does, throwing ValueError when there is none.
     *
     * @param Expr $call Call node.
     * @param list<ExpressionData> $arguments Evaluated arguments.
     * @return CallInstanceData|null Exact conversion; null for other calls.
     * @throws UnsupportedException For a value of another type or arguments that do not bind to the parameter.
     */
    private function enumFrom(Expr $call, array $arguments): ?CallInstanceData
    {
        $enum = $call instanceof Expr\StaticCall && $call->class instanceof Node\Name && $call->name instanceof Node\Identifier && $call->name->toLowerString() === 'from'
            ? $this->names->enum($call->class)
            : null;
        if (!$call instanceof Expr\StaticCall || $enum === null || $enum->model->backing === null) {
            return null;
        }
        if (count($arguments) !== 1 || !$this->positional->bindsByPosition($call)) {
            throw new UnsupportedException("Unsupported arguments of {$enum->name()}::from(): exactly one plain argument is supported.");
        }

        $throwables = $this->scope->classes()->throwables();
        $case = $enum->caseOf($arguments[0]);
        $missing = $case->sort->nullness($case->term);

        return new CallInstanceData(
            SmtBuilder::true(),
            new ExpressionData($enum, SmtBuilder::nonNull($case->term)),
            SmtBuilder::not($missing),
            [new CallExceptionData(ThrowableType::exactly(strtolower(\ValueError::class), $throwables), $missing)],
        );
    }

    /**
     * Creates an exception, whose standard constructor only stores its message, code and previous exception, which
     * are not modelled.
     *
     * @param Expr $call Call node.
     * @param list<ExpressionData> $arguments Evaluated arguments.
     * @return CallInstanceData|null Exact creation without effects on object state; null for other calls.
     * @throws UnsupportedException For unsupported exception classes or arguments PHP rejects or converts.
     */
    private function exception(Expr $call, array $arguments): ?CallInstanceData
    {
        $throwables = $this->scope->classes()->throwables();
        $name = $call instanceof Expr\New_ && $call->class instanceof Node\Name && $throwables->describes($call->class) ? $call->class : null;
        if ($name === null) {
            return null;
        }

        $class = $throwables->creatable($name);
        [$message, $code, $previous] = [...$arguments, null, null, null];
        $message?->requireSort(new ByteStringType());
        $code?->requireSort(SortEnum::Int);
        if (count($arguments) > 3 || !($previous === null || $previous->sort instanceof NullType || $previous->sort instanceof ThrowableType)) {
            throw new UnsupportedException("Unsupported arguments of {$name->toString()}: only a message, a code and a previous exception are supported.");
        }

        return new CallInstanceData(SmtBuilder::true(), ThrowableType::exactly($class, $throwables)->value(), SmtBuilder::true(), []);
    }

    /**
     * Creates an object of a class without a constructor: its properties start from their defaults, the others uninitialized.
     *
     * @param ObjectType $type Type of the object.
     * @param list<ExpressionData> $arguments Evaluated arguments, which must be none.
     * @param HeapData $heap Heap before the creation.
     * @return CallInstanceData Exact creation.
     * @throws UnsupportedException When arguments are passed or a default is not a supported constant.
     */
    private function defaultConstruct(ObjectType $type, array $arguments, HeapData $heap): CallInstanceData
    {
        if ($arguments !== []) {
            throw new UnsupportedException("Call to {$type->name()}::__construct() must pass no arguments.");
        }

        [$reference, $after, $allocated] = $heap->allocate($type->model());
        $after = (new DefaultInitialization($this->constant))->initialize($type->model(), $after, $reference);

        return new CallInstanceData(SmtBuilder::true(), new ExpressionData($type, $reference), $allocated, [], $after);
    }

    /**
     * Creates an object through its verified constructor, which leaves every property initialized and refined and
     * may change its declared targets like any other call.
     *
     * @param ObjectType $type Type of the object.
     * @param Stmt\ClassMethod $constructor Verified constructor.
     * @param list<ExpressionData> $arguments Evaluated arguments.
     * @param SymbolicStateData $state Caller state before the creation.
     * @param HeapData $heap Heap before the creation.
     * @return CallInstanceData Constructor precondition, new reference, contract and heap after construction.
     * @throws UnsupportedException For mismatched arguments or unsupported contracts.
     */
    private function contractConstruct(ObjectType $type, Stmt\ClassMethod $constructor, array $arguments, SymbolicStateData $state, HeapData $heap): CallInstanceData
    {
        $signature = $this->signatures->read($constructor, $this->integers);
        $scope = $this->parameters($signature, $arguments, $type->name() . '::__construct');
        [$reference, $allocated, $fact] = $heap->allocate($type->model());
        $initial = (new DefaultInitialization($this->constant))->initialize($type->model(), $allocated, $reference, array_map(static fn (ExpressionData $parameter): ExpressionData => $parameter->withoutSafety(), $scope));
        $call = $this->initialize($this->inheritedConstructor($type->model()) ?? throw new \LogicException('No constructor.'), new ExpressionData($type, $reference), $scope, $signature, $state, $initial);

        return new CallInstanceData(
            $call->precondition,
            $call->result,
            SmtBuilder::and($fact, $call->assumption, $this->invariantsOf([$call->result], $call->heap ?? throw new \LogicException('No heap.'), $state->path)),
            array_map(static fn (CallExceptionData $exception): CallExceptionData => new CallExceptionData($exception->exception, SmtBuilder::and($fact, $exception->assumption), $exception->heap), $call->exceptions),
            $call->heap,
            $call->framed,
            $call->invariants,
        );
    }

    /**
     * Returns the constructor whose code creating an object of a class runs first: its own or the nearest inherited one.
     *
     * @param ClassModelData $class Class.
     * @return Stmt\ClassMethod|null Declared constructor, or null when neither the class nor one it extends has any.
     */
    private function inheritedConstructor(ClassModelData $class): ?Stmt\ClassMethod
    {
        foreach ($class->lineage() as $ancestor) {
            if (isset($ancestor->methods['__construct'])) {
                return $ancestor->methods['__construct'];
            }
        }

        return null;
    }

    /**
     * Models `parent::__construct()` in a constructor.
     *
     * The inherited constructor was verified for a new object, so the state it handles must still be that of one.
     *
     * @param list<ExpressionData> $arguments Arguments.
     * @param SymbolicStateData $state State at the call.
     * @return CallInstanceData Instantiated contract, without a value.
     * @throws UnsupportedException Outside a constructor, or when the inherited constructor is not certain, accessible and verified.
     */
    private function constructParent(array $arguments, SymbolicStateData $state): CallInstanceData
    {
        $object = $state->variables['this'] ?? null;
        $heap = $state->heap;
        if ($object === null || $heap === null || $this->heaps->constructing() !== $object->term) {
            throw new UnsupportedException('Unsupported call to parent::__construct(): only a constructor may call it.');
        }
        $parent = $this->parentType($object) ?? throw new UnsupportedException('Unsupported call to parent::__construct(): the verified source does not declare the parent class exactly once.');
        $constructor = $this->scope->constructor($parent->model());
        $declared = $this->inheritedConstructor($parent->model());
        if ($constructor === null || $declared === null || !$this->scope->declarations()->accessible($constructor, $parent->key, $this->caller)) {
            throw new UnsupportedException("Unsupported call to parent::__construct(): {$parent->name()} has no certain, accessible constructor.");
        }
        $name = "{$parent->name()}::__construct";
        $this->verified($constructor, $name);
        $signature = $this->signatures->read($constructor, $this->integers);
        $scope = $this->parameters($signature, $arguments, $name);
        $initial = (new DefaultInitialization($this->constant))->initialize($parent->model(), $heap, $object->term, array_map(static fn (ExpressionData $parameter): ExpressionData => $parameter->withoutSafety(), $scope), false);
        $unchanged = array_map(static fn (PropertyModelData $property): string => SmtBuilder::and(
            SmtBuilder::apply('=', $heap->isInitialized($property, $object->term), $initial->isInitialized($property, $object->term)),
            SmtBuilder::implies($initial->isInitialized($property, $object->term), SmtBuilder::apply('=', $heap->read($property, $object->term), $initial->read($property, $object->term))),
        ), $parent->model()->slots());
        $call = $this->initialize($declared, new ExpressionData($parent, $object->term), $scope, $signature, $state, $heap);

        return new CallInstanceData(
            SmtBuilder::and($call->precondition, ...$unchanged),
            VoidType::value(),
            $call->assumption,
            $call->exceptions,
            $call->heap,
            $call->framed,
            $call->invariants,
        );
    }

    /**
     * Models a constructor initializing the part of an object that its class and the classes it extends declare.
     *
     * @param Stmt\ClassMethod $constructor Declared constructor whose contract describes the result.
     * @param ExpressionData $object Object of its class or a subclass, whose other properties keep their state.
     * @param array<string, ExpressionData> $scope Converted arguments by the parameter names of the called constructor, which are those of the declared one.
     * @param SignatureData $signature Signature of the called constructor.
     * @param SymbolicStateData $state State at the call.
     * @param HeapData $initial Object state in which the constructor runs.
     * @return CallInstanceData Instantiated contract, whose value is the object.
     */
    private function initialize(Stmt\ClassMethod $constructor, ExpressionData $object, array $scope, SignatureData $signature, SymbolicStateData $state, HeapData $initial): CallInstanceData
    {
        $this->abstracted = true;
        $this->verified($constructor, ($this->scope->declarations()->classOf($constructor) ?? '') . '::__construct');
        $contracts = $this->contracts->read($constructor);
        $before = $initial->asEntry();
        $requires = $this->heaps->within($before, fn (): ExpressionData => $this->contract($constructor, $contracts->requires, $scope), $state->path);
        $frame = $this->frames->resolve($contracts->modifies, $scope, $before->next);
        [$after, $effects] = $this->effects($frame, $before);

        $built = $this->declaredReceiver($object, $constructor);
        $type = ObjectType::of($built->sort) ?? throw new \LogicException('Not an object.');
        $facts = [$effects];
        foreach ($type->model()->slots() as $property) {
            $value = new ExpressionData($property->type, $this->fresh($property->type->smtSort()));
            $after = $after->withStored($property, $built->term, $value->term);
            $facts[] = SmtBuilder::and($this->heaps->valueFacts($value, $after, $this->integers), $property->refinement($value->term));
        }
        $ensures = $this->heaps->within($after, fn (): ExpressionData => $this->contract($constructor, $contracts->ensures, [...$scope, 'this' => $built]), $state->path);
        $entry = $state->heap ?? throw new \LogicException('No heap.');
        $passed = array_values($scope);
        $abandoned = new FrameData([...$frame->entries, new FrameEntryData($type, $built->term, SmtBuilder::true(), null)], $before->next);

        return new CallInstanceData(
            SmtBuilder::and($signature->refinement($scope), $requires->safe, $requires->term),
            $object,
            SmtBuilder::and(...[...$facts, $ensures->safe, $ensures->term, $this->invariantsOf($passed, $after, $state->path), $this->invariants?->established($built, $after, $state->path) ?? SmtBuilder::true()]),
            $this->exceptions($constructor, $contracts->throws, $scope, $abandoned, $before, $state, $passed),
            $after->withEntry($entry),
            SmtBuilder::and(...array_map(fn (FrameEntryData $entry): string => $this->permits($entry), $frame->entries)),
            $this->invariantsOf($passed, $before, $state->path),
        );
    }

    /**
     * Introduces the result of a call, which its contract abstracts even when it has no value.
     *
     * @param SignatureData $signature Callee signature.
     * @return ExpressionData Fresh constant of the return type, or the void value.
     */
    private function result(SignatureData $signature): ExpressionData
    {
        $this->abstracted = true;

        return $signature->returnSort instanceof VoidType ? VoidType::value() : new ExpressionData($signature->returnSort, $this->fresh($signature->returnSort->smtSort()));
    }

    /**
     * Tells whether some call was replaced by its callee's contract, so that a violation is only a candidate.
     *
     * @return bool True once a call was abstracted.
     */
    public function hasAbstracted(): bool
    {
        return $this->abstracted || $this->symbols !== [];
    }

    /**
     * Introduces a fresh constant of a call's effect, counted with the call results as an abstraction.
     *
     * @param string $sort SMT sort.
     * @return string Constant name.
     */
    private function fresh(string $sort): string
    {
        $symbol = $this->signatures->naming()->callResultSymbol(count($this->symbols) + 1);
        $this->symbols[$symbol] = $sort;

        return $symbol;
    }

    /**
     * Binds a callee's parameters to the arguments of a call, as PHP passes them: an omitted argument takes the
     * parameter's default, unless a later parameter requires one.
     *
     * @param SignatureData $signature Callee signature.
     * @param list<ExpressionData> $arguments Evaluated arguments.
     * @param string $name Callee name for messages.
     * @return array<string, ExpressionData> Parameter name mapped to its value.
     * @throws UnsupportedException When the arguments do not match the parameters.
     */
    private function parameters(SignatureData $signature, array $arguments, string $name): array
    {
        $names = array_keys($signature->parameters);
        $most = count($names);
        $least = 1 + max([-1, ...array_keys(array_diff($names, array_keys($signature->defaults)))]);
        if (count($arguments) < $least || count($arguments) > $most) {
            $expected = $least === $most ? "exactly {$most}" : "{$least} to {$most}";
            throw new UnsupportedException("Call to {$name}() must pass {$expected} " . ($most === 1 ? 'argument.' : 'arguments.'));
        }

        $scope = [];
        foreach ($names as $index => $parameter) {
            $scope[$parameter] = $this->argument($arguments[$index] ?? ($this->constant)($signature->defaults[$parameter]), $signature->parameters[$parameter]->sort, $name, $parameter);
        }

        return $scope;
    }

    /**
     * Converts an argument to its parameter's declared type, as PHP passes it.
     *
     * @param ExpressionData $argument Argument value.
     * @param TypeInterface $type Declared parameter type.
     * @param string $callee Callee name for messages.
     * @param string $parameter Parameter name for messages.
     * @return ExpressionData Argument of the parameter type.
     * @throws UnsupportedException When the parameter type does not accept the argument.
     */
    private function argument(ExpressionData $argument, TypeInterface $type, string $callee, string $parameter): ExpressionData
    {
        try {
            return $argument->assignedTo($type);
        } catch (UnsupportedException) {
            throw new UnsupportedException("Call to {$callee}() passes a value of another type to \${$parameter}.");
        }
    }

    /**
     * Rejects callees that receive or return object references, whose effects on object state calls do not model yet.
     *
     * @param SignatureData $signature Callee signature.
     * @param string $name Callee name for the message.
     * @throws UnsupportedException When a parameter or the result is an object reference.
     */
    protected function assertNoObjects(SignatureData $signature, string $name): void
    {
        $types = [$signature->returnSort, ...array_map(static fn (ExpressionData $parameter): TypeInterface => $parameter->sort, array_values($signature->parameters))];
        foreach ($types as $type) {
            if (ObjectType::of($type) !== null) {
                throw new UnsupportedException("Unsupported call to {$name}(): calls passing or returning objects are not supported.");
            }
        }
    }

    /**
     * Returns the solver constants introduced for call results so far.
     *
     * @return array<string, string> Constant name mapped to its SMT sort.
     */
    public function symbols(): array
    {
        return $this->symbols;
    }

    /**
     * Returns the verified declaration a call invokes.
     *
     * @param Expr $call Function or static method call.
     * @return Stmt\Function_|Stmt\ClassMethod Callee whose contract has been verified.
     * @throws UnsupportedException When the callee is unknown, has no contract, is not verified or is still being verified.
     */
    private function callee(Expr $call): Stmt\Function_|Stmt\ClassMethod
    {
        $callee = $this->scope->declarations()->resolve($call, $this->caller)
            ?? throw new UnsupportedException('Unsupported call to ' . self::writtenName($call) . '(): the callee is not a function or static method certainly declared in the verified source.' . self::importHint($call));
        return $this->verified($callee, $callee->name->toString());
    }

    /**
     * Requires a callee to have a verified contract.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $callee Callee declaration.
     * @param string $name Callee name for messages.
     * @return Stmt\Function_|Stmt\ClassMethod The callee.
     * @throws UnsupportedException When the callee has no contract, is not verified or is still being verified.
     */
    private function verified(Stmt\Function_|Stmt\ClassMethod $callee, string $name): Stmt\Function_|Stmt\ClassMethod
    {
        $result = $this->scope->result($callee);

        return match (true) {
            !$this->contracts->hasContract($callee) => throw new UnsupportedException("Call to {$name}() cannot be verified: {$name} has no contract."),
            $result === null => throw new UnsupportedException("Call to {$name}() cannot be verified: {$name} is recursive or not yet verified."),
            $result->status !== VerificationStatus::Verified => throw new UnsupportedException("Call to {$name}() relies on a contract that is not verified: {$name} is {$result->status->value}."),
            default => $this->depend($callee),
        };
    }

    /**
     * Records that the caller relies on a callee's verified contract, so that revoking it revokes the caller.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $callee Verified callee.
     * @return Stmt\Function_|Stmt\ClassMethod The callee.
     */
    private function depend(Stmt\Function_|Stmt\ClassMethod $callee): Stmt\Function_|Stmt\ClassMethod
    {
        $this->scope->depend($this->caller, $callee);

        return $callee;
    }

    /**
     * Suggests how to make an unqualified call certain, which may fall back to a global function.
     *
     * @param Expr $call Function or static method call.
     * @return string Hint preceded by a space, or an empty string.
     */
    private static function importHint(Expr $call): string
    {
        if (!$call instanceof Expr\FuncCall || !$call->name instanceof Node\Name || !$call->name->isUnqualified() || $call->name->isFullyQualified()) {
            return '';
        }

        $name = $call->name->toString();
        $native = function_exists($name) && (new \ReflectionFunction($name))->isInternal() ? " To call the PHP function, write \\{$name}()." : '';

        return (FunctionNameResolver::explain($call) ?: ' Import it with use function or write its fully qualified name if another file declares it.') . $native;
    }

    /**
     * Describes the callee of a call as written in the source.
     *
     * @param Expr $call Function or static method call.
     * @return string Name, Class::method, or the node type for dynamic callees.
     */
    private static function writtenName(Expr $call): string
    {
        return match (true) {
            $call instanceof Expr\FuncCall && $call->name instanceof Node\Name => $call->name->toString(),
            $call instanceof Expr\StaticCall && $call->class instanceof Node\Name && $call->name instanceof Node\Identifier => $call->class->toString() . '::' . $call->name->toString(),
            default => $call->getType(),
        };
    }
}
