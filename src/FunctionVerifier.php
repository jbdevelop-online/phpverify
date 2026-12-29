<?php

declare(strict_types=1);

namespace PHPVerify;

use PhpParser\Error;
use PhpParser\Node\Stmt;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PhpParser\Parser;
use PHPVerify\Analysis\Compiler\ContractExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ClassModelData;
use PHPVerify\Analysis\Data\ExecutionResultData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Data\ReturnPointData;
use PHPVerify\Analysis\Data\ThrowPointData;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Escape\DestructorAnalysis;
use PHPVerify\Analysis\Escape\SourceCode;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionEngine;
use PHPVerify\Analysis\Heap\ArrayWrapperScanner;
use PHPVerify\Analysis\Heap\ClassTrustInterface;
use PHPVerify\Analysis\Heap\FrameResolver;
use PHPVerify\Analysis\Heap\LoopHeapEffects;
use PHPVerify\Analysis\Heap\PropertyWriteScanner;
use PHPVerify\Analysis\Heap\ReflectionScanner;
use PHPVerify\Analysis\Semantics\MathematicalIntegerSemantics;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\SourceTreeInterface;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Type\VoidType;
use PHPVerify\Contract\ClassRegistry;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Contract\Data\ContractExpressionData;
use PHPVerify\Contract\Data\ContractsData;
use PHPVerify\Contract\Data\LexicalScopeData;
use PHPVerify\Contract\Data\ProjectEvidenceData;
use PHPVerify\Contract\Data\SignatureData;
use PHPVerify\Contract\FunctionNameResolver;
use PHPVerify\Contract\LoopContractReader;
use PHPVerify\Contract\PhpDoc\PhpDocVariableTypes;
use PHPVerify\Contract\SignatureReader;
use PHPVerify\Contract\ThrowableRegistry;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\Verification\AbstractionEnum;
use PHPVerify\Verification\AnalysisHeaps;
use PHPVerify\Verification\BuiltObjectTrust;
use PHPVerify\Verification\ConstructorAnalysis;
use PHPVerify\Verification\ContractCallResolver;
use PHPVerify\Verification\ContractClauses;
use PHPVerify\Verification\ContractCompatibility;
use PHPVerify\Verification\ContractLoopResolver;
use PHPVerify\Verification\Data\ExplorationData;
use PHPVerify\Verification\Data\PreparedAnalysisData;
use PHPVerify\Verification\Data\ReturnPathData;
use PHPVerify\Verification\Data\ThrowPathData;
use PHPVerify\Verification\DeclarationRegistry;
use PHPVerify\Verification\DefaultInitialization;
use PHPVerify\Verification\ExceptionalContract;
use PHPVerify\Verification\ExitObligations;
use PHPVerify\Verification\ForeignWrites;
use PHPVerify\Verification\InvariantChecker;
use PHPVerify\Verification\LoadedTree;
use PHPVerify\Verification\ObligationChecker;
use PHPVerify\Verification\ResultWriter;
use PHPVerify\Verification\ScopeClassTrust;
use PHPVerify\Verification\ReleaseChecker;
use PHPVerify\Verification\VerificationScope;

/**
 * Verifies one annotated function against its contracts; every collaborator is replaceable.
 */
readonly class FunctionVerifier
{
    private SignatureReader $signatures;
    private ContractReader $contracts;
    private ExecutionEngine $engine;
    private ExpressionCompiler $contractCompiler;
    private ObligationChecker $obligations;
    private ContractClauses $clauses;
    private AnalysisHeaps $heaps;
    private ResultWriter $results;

    /** @var \WeakMap<ClassModelData, bool> Whether the transitions of a class permit a call that changes nothing. */
    private \WeakMap $unchanged;

    /** @var \WeakMap<Stmt\Function_|Stmt\ClassMethod, true> Functions verified with candidate conditions about the objects of their loops. */
    private \WeakMap $inductive;

    /** @var \WeakMap<Stmt\Function_|Stmt\ClassMethod, list<string>> Functions whose absence the source of a declaration itself assumes. */
    private \WeakMap $assumptions;

    /**
     * @param Parser $parser Parser for contract expressions.
     * @param Solver $solver Decides verification conditions.
     * @param SignatureReader|null $signatures Signature reader; null uses the default.
     * @param ContractReader|null $contracts Contract reader; null reads Requires/Ensures with $parser.
     * @param ExecutionEngine|null $engine Symbolic executor; null uses the default.
     * @param ExpressionCompiler|null $contractCompiler Contract compiler; null uses mathematical integers.
     * @param ObligationChecker|null $obligations Obligation checker; null uses $solver.
     */
    public function __construct(
        private Parser $parser,
        private Solver $solver,
        ?SignatureReader $signatures = null,
        ?ContractReader $contracts = null,
        ?ExecutionEngine $engine = null,
        ?ExpressionCompiler $contractCompiler = null,
        ?ObligationChecker $obligations = null,
    ) {
        $this->signatures = $signatures ?? new SignatureReader();
        $this->contracts = $contracts ?? new ContractReader($parser);
        $this->engine = $engine ?? new ExecutionEngine(variableTypes: new PhpDocVariableTypes());
        $this->contractCompiler = $contractCompiler ?? new ContractExpressionCompiler(
            new MathematicalIntegerSemantics(),
            limits: $this->engine->limits(),
            functions: $this->engine->functions(),
            builtins: $this->engine->builtins(),
            heaps: $this->engine->heaps(),
            names: $this->engine->names(),
        );
        $this->obligations = $obligations ?? new ObligationChecker($solver);
        $this->unchanged = new \WeakMap();
        $this->inductive = new \WeakMap();
        $this->assumptions = new \WeakMap();
        $this->clauses = new ContractClauses($this->contractCompiler, $this->contracts, $this->engine->size());
        $this->heaps = new AnalysisHeaps($this->engine->heaps(), $this->contractCompiler->heaps());
        $this->results = new ResultWriter($solver, $this->obligations);
    }

    /**
     * Tells whether the function declares a contract.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @return bool True when the function should be verified.
     */
    public function hasContract(Stmt\Function_|Stmt\ClassMethod $function): bool
    {
        return $this->contracts->hasContract($function);
    }

    /**
     * Lists the functions assumed to be undeclared on which a declaration's settled result rests: those of its own source and
     * of every declaration whose verified contract, or whose part in keeping objects well-formed, its proof used.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @param VerificationScope $scope Source declarations and settled results.
     * @return list<string> Distinct fully qualified names in alphabetical order.
     */
    public function assumedUndeclared(Stmt\Function_|Stmt\ClassMethod $function, VerificationScope $scope): array
    {
        $trust = $this->classTrust($scope);
        $names = $visited = [];
        $pending = [$function];
        while ($pending !== []) {
            $current = array_pop($pending);
            if (isset($visited[spl_object_id($current)])) {
                continue;
            }
            $visited[spl_object_id($current)] = true;
            if (!$this->assumptions->offsetExists($current)) {
                $this->assumptions->offsetSet($current, $this->assumedDirectly($current, $scope));
            }
            $names[] = $this->assumptions->offsetGet($current);
            $classes = array_map($scope->classes()->model(...), $scope->reliance($current));
            $establishing = array_map(static fn (ClassModelData $class): array => $trust instanceof ScopeClassTrust ? $trust->establishing($class) : array_values($class->methods), $classes);
            $pending = [...$pending, ...$scope->dependencies($current), ...array_merge(...$establishing)];
        }

        return FunctionNameResolver::distinct(array_merge(...$names));
    }

    /**
     * Lists the functions assumed to be undeclared because of unqualified calls in a declaration's body, its contracts and
     * loop annotations, those of the interface methods it implements, and the contracts of the classes whose objects it may use.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @param VerificationScope $scope Source declarations.
     * @return list<string> Distinct fully qualified names in alphabetical order.
     */
    private function assumedDirectly(Stmt\Function_|Stmt\ClassMethod $function, VerificationScope $scope): array
    {
        $loops = array_values((new NodeFinder())->find($function->stmts ?? [], static fn (Node $node): bool => $node instanceof Stmt && LexicalScopeData::of($node) !== null));
        try {
            $implemented = $function instanceof Stmt\ClassMethod ? $scope->classes()->implemented($function) : [];
        } catch (UnsupportedException) {
            $implemented = [];
        }
        $classes = array_map(static fn (ClassModelData $class): Stmt\ClassLike => $class->declaration, $scope->classes()->classesUsedBy($function));
        $contracts = array_map($this->contracts->expressions(...), [$function, ...$implemented, ...$classes]);

        return FunctionNameResolver::assumedUndeclaredIn([$function, ...array_merge(...$contracts), ...array_merge(...array_map($this->annotations(...), $loops))]);
    }

    /**
     * Lists the expressions annotating a loop.
     *
     * @param Stmt $loop Loop statement.
     * @return list<Node\Expr> Expressions; empty when an annotation is malformed, which verifying the function reports.
     */
    private function annotations(Stmt $loop): array
    {
        try {
            $annotations = $this->loopContracts()->read($loop);

            return array_map($this->contracts->parse(...), [...$annotations->invariants, ...$annotations->variant === null ? [] : [$annotations->variant]]);
        } catch (UnsupportedException | Error) {
            return [];
        }
    }

    /**
     * Tells whether a method without a contract may break the transitions of its class, so that it must be reported: an
     * instance method that may change any object, calls code that may, or changes nothing where that is not permitted, or
     * a static method or constructor that writes an existing object itself, may put it into an ArrayObject, may write
     * it through reflection or runs its constructor again.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @param VerificationScope $scope Source declarations.
     * @return bool True when the function is such a method.
     */
    public function escapesTransitions(Stmt\Function_|Stmt\ClassMethod $function, VerificationScope $scope): bool
    {
        if (!$function instanceof Stmt\ClassMethod || $this->hasContract($function) || !$scope->classes()->declaresTransitions($function)) {
            return false;
        }

        return (new PropertyWriteScanner())->reconstructs($function) || (new ArrayWrapperScanner())->wrapsObjects([$function]) || (new ReflectionScanner())->mayReflect([$function]) || match (true) {
            SignatureReader::isConstructor($function) => (new PropertyWriteScanner())->writesOthers($function),
            $function->isStatic() => (new PropertyWriteScanner())->writes($function),
            default => (new LoopHeapEffects())->changes($function) || !$this->permitsNoChange($function, $scope),
        };
    }

    /**
     * Tells whether the transitions of a method's class permit a call that changes nothing, for every state in which its
     * properties are initialized. Decided once per class.
     *
     * @param Stmt\ClassMethod $method Instance method.
     * @param VerificationScope $scope Source declarations.
     * @return bool False also when the transitions are unsupported or the solver cannot decide.
     */
    private function permitsNoChange(Stmt\ClassMethod $method, VerificationScope $scope): bool
    {
        try {
            $class = $scope->classes()->model($scope->declarations()->declaringClass($method));

            if (!$this->unchanged->offsetExists($class)) {
                $this->unchanged->offsetSet($class, $this->establishesNoChange($class, $method, $scope));
            }

            return $this->unchanged->offsetGet($class);
        } catch (UnsupportedException) {
            return false;
        }
    }

    /**
     * Decides whether the transitions of a class hold between a state and itself.
     *
     * @param ClassModelData $class Class declaring transitions.
     * @param Stmt\ClassMethod $method Method of the class.
     * @param VerificationScope $scope Source declarations.
     * @return bool True when the solver finds no state for which one does not.
     * @throws UnsupportedException When a transition is unsupported.
     */
    private function establishesNoChange(ClassModelData $class, Stmt\ClassMethod $method, VerificationScope $scope): bool
    {
        $this->contractCompiler->names()->begin($scope->classes()->enums(), $class->key, $scope->classes()->constants());
        $state = $this->beginHeap($method, $scope) ?? throw new UnsupportedException('Unsupported transition: object state is not available.');
        $type = $scope->classes()->receiverType($class->key);
        $receiver = new ExpressionData($type, $this->signatures->naming()->receiverSymbol());
        $permitted = SmtBuilder::and(...array_values($this->invariants()->transitions($receiver, $state)));
        $initialized = SmtBuilder::and(...array_map(static fn (PropertyModelData $property): string => $state->isInitialized($property, $receiver->term), $class->slots()));
        $violation = SmtBuilder::and($initialized, $this->heaps->facts(), SmtBuilder::not($permitted));

        return $this->solver->check([$receiver->term => $type->smtSort(), ...$this->heaps->symbols()], $violation)->status === SolverStatus::Unsatisfiable;
    }

    /**
     * Creates the scope in which declarations analysed together may call each other.
     *
     * @param list<Node> $nodes Name-resolved top-level nodes of the analysed source, of one file or several.
     * @param ProjectEvidenceData|null $outside What is known about other code; null knows nothing.
     * @param list<SourceTreeInterface>|null $source The whole source where $nodes are only the part contracts may depend on; null when they are all.
     * @return VerificationScope Scope without results, resolving calls with the engine's function call policy.
     */
    public function scope(array $nodes, ?ProjectEvidenceData $outside = null, ?array $source = null): VerificationScope
    {
        $classes = $this->classes($nodes, $outside ?? ProjectEvidenceData::none());

        $code = new SourceCode($source ?? [new LoadedTree($nodes)]);
        $releases = new ReleaseChecker(new DestructorAnalysis($code, $classes->hierarchy()->unseenOverride(...)));

        return new VerificationScope(new DeclarationRegistry($nodes, $this->engine->functions(), $classes->hierarchy()), $classes, new ForeignWrites($code), $releases);
    }

    /**
     * Creates the registry of the classes declared in the analysed source; override to admit or reject class features.
     *
     * @param list<Node> $nodes Name-resolved top-level nodes of the analysed source, of one file or several.
     * @param ProjectEvidenceData $outside What is known about other code.
     * @return ClassRegistry Registry mapping property types with the signature reader's type mapper.
     */
    protected function classes(array $nodes, ProjectEvidenceData $outside): ClassRegistry
    {
        return new ClassRegistry($nodes, $this->signatures->types(), contracts: $this->contracts, outside: $outside);
    }

    /**
     * Verifies the function, reporting unsupported input as unknown.
     *
     * Calls are supported only with a scope, and only of callees whose verified result the scope records.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Annotated function declaration.
     * @param VerificationScope|null $scope Source declarations and verified callees; null makes calls of functions and static methods unknown.
     * @return VerificationResult Verification outcome.
     */
    public function verify(Stmt\Function_|Stmt\ClassMethod $function, ?VerificationScope $scope = null): VerificationResult
    {
        if ($function instanceof Stmt\ClassMethod && $function->stmts === null) {
            return ResultWriter::result($function, VerificationStatus::Unknown, 'Abstract method: its contract is not verified on its own; each implementation in the analysed source is checked against it.');
        }

        if ($scope !== null && $this->escapesTransitions($function, $scope)) {
            return ResultWriter::result($function, VerificationStatus::Unknown, 'Cannot establish class transition: the method has no contract, and what it may do is not known to be permitted.');
        }

        try {
            return $this->verifySupported($function, $scope);
        } catch (UnsupportedException | Error $exception) {
            $result = ResultWriter::result($function, VerificationStatus::Unknown, $exception->getMessage(), $exception instanceof UnsupportedException ? $exception->sourceLine() : null);

            return $result->besides($this->obstacles($function, $scope, $result));
        }
    }

    /**
     * Lists the unsupported constructs of a function that its result does not name.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @param VerificationScope|null $scope Source declarations, or null.
     * @param VerificationResult $result Result naming the construct at which the analysis stopped.
     * @return array<int, list<string>> Distinct messages by line.
     */
    private function obstacles(Stmt\Function_|Stmt\ClassMethod $function, ?VerificationScope $scope, VerificationResult $result): array
    {
        $found = [];
        foreach ($this->engine->obstacles($function->stmts ?? [], fn (Expr $call) => $this->assertCallable($call, $function, $scope)) as $obstacle) {
            $line = (int) $obstacle->sourceLine();
            $isNamed = str_starts_with($result->message, $obstacle->getMessage()) && in_array($result->causeLine, [null, $line], true);
            if (!$isNamed && !in_array($obstacle->getMessage(), $found[$line] ?? [], true)) {
                $found[$line][] = $obstacle->getMessage();
            }
        }

        return $found;
    }

    /**
     * Requires a call by name to have a contract or a model.
     *
     * @param Expr $call Call of any kind; only functions called by their name are judged.
     * @param Stmt\Function_|Stmt\ClassMethod $function Function containing it.
     * @param VerificationScope|null $scope Source declarations, or null.
     * @throws UnsupportedException When neither is known.
     */
    private function assertCallable(Expr $call, Stmt\Function_|Stmt\ClassMethod $function, ?VerificationScope $scope): void
    {
        if (!$call instanceof Expr\FuncCall || !$call->name instanceof Name || $this->engine->builtins()->find($call->name->toString()) !== null) {
            return;
        }
        $callee = $scope?->declarations()->resolve($call, $function);
        if ($callee === null || !$this->contracts->hasContract($callee)) {
            throw new UnsupportedException("Unsupported call to {$call->name->toString()}()");
        }
    }

    /**
     * Runs the verification pipeline on a function assumed to be supported.
     *
     * A function that is not verified is analysed once more when its loops have candidate conditions about objects,
     * which that analysis assumes at the loop heads and must establish; its result counts only when it verifies.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Annotated function declaration.
     * @param VerificationScope|null $scope Source declarations and verified callees, or null.
     * @return VerificationResult Verification outcome.
     * @throws UnsupportedException When any stage leaves the supported subset.
     */
    protected function verifySupported(Stmt\Function_|Stmt\ClassMethod $function, ?VerificationScope $scope = null): VerificationResult
    {
        $this->inductive->offsetUnset($function);
        [$result, $refinable] = $this->decided($function, $scope);
        if (!$refinable || $result->status !== VerificationStatus::Unknown) {
            return $result;
        }

        $this->inductive->offsetSet($function, true);
        try {
            $refined = $this->decided($function, $scope)[0];
        } catch (UnsupportedException) {
            $refined = $result;
        }
        if ($refined->status !== VerificationStatus::Verified) {
            $this->inductive->offsetUnset($function);

            return $result;
        }

        return $refined;
    }

    /**
     * Explores a function and decides its obligations and postconditions.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Annotated function declaration.
     * @param VerificationScope|null $scope Source declarations and verified callees, or null.
     * @return array{VerificationResult, bool} Outcome, and whether loops had conditions about objects that were not tried.
     * @throws UnsupportedException When any stage leaves the supported subset.
     */
    private function decided(Stmt\Function_|Stmt\ClassMethod $function, ?VerificationScope $scope): array
    {
        $exploration = $this->explored($function, $scope, false);
        $scope?->rely($function, $this->heaps->relied());
        $violation = $this->obligations->firstViolation($exploration->symbols, $exploration->precondition, $exploration->obligations, $exploration->operations);
        if ($violation !== null) {
            return [$this->disproved($function, $exploration) ?? $this->results->violated($function, $violation, $exploration, $this->distrustHint($scope)), $exploration->refinable];
        }

        $check = $this->solver->check($exploration->symbols, SmtBuilder::and($exploration->precondition, $exploration->violation()));
        $outcome = $this->results->decided($function, $check, $exploration, $check->status === SolverStatus::Satisfiable ? $this->distrustHint($scope) : '');

        return [$outcome, $exploration->refinable];
    }

    /**
     * Searches an execution that violates the contract although other inputs leave the function unverified, as an overflow does.
     *
     * Nothing is concluded from a contract that may be undefined.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Annotated function declaration.
     * @param ExplorationData $exploration Explored function, some obligation of which is not established.
     * @return VerificationResult|null Disproved result, or null when the paths are not exact or no such execution was found.
     */
    private function disproved(Stmt\Function_|Stmt\ClassMethod $function, ExplorationData $exploration): ?VerificationResult
    {
        if ($exploration->abstractions !== []) {
            return null;
        }
        $undefined = $exploration->undefinedContract();
        if ($undefined !== SmtBuilder::false() && $this->solver->check($exploration->symbols, $undefined)->status !== SolverStatus::Unsatisfiable) {
            return null;
        }
        $modelled = $exploration->modelled();
        foreach ($modelled->contractViolations() as $part => $violation) {
            $check = $this->solver->check($modelled->symbols, SmtBuilder::and($modelled->precondition, $violation));
            if ($check->status === SolverStatus::Satisfiable) {
                return $this->results->disproved($function, $part, $check, $modelled, $violation);
            }
        }

        return null;
    }

    /**
     * Explores the symbolic paths of a function without deciding whether its contract holds on them.
     *
     * Conclusions about executions may be drawn from the paths only for a declaration the scope records as verified.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Annotated function declaration.
     * @param VerificationScope|null $scope Source declarations and verified callees, or null.
     * @return ExplorationData Paths with the results the contract admits on them.
     * @throws UnsupportedException When any stage leaves the supported subset.
     */
    public function explore(Stmt\Function_|Stmt\ClassMethod $function, ?VerificationScope $scope = null): ExplorationData
    {
        return $this->explored($function, $scope, true);
    }

    /**
     * Explores the symbolic paths of a function, verified or not, for objects known to be well-formed.
     *
     * Only a violation may be concluded from the paths, and only for objects that verified constructors and methods build.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Annotated function declaration.
     * @param VerificationScope $scope Source declarations and verified callees.
     * @return ExplorationData Paths with the results the contract admits on them.
     * @throws UnsupportedException When any stage leaves the supported subset.
     */
    public function exploreForBuiltObjects(Stmt\Function_|Stmt\ClassMethod $function, VerificationScope $scope): ExplorationData
    {
        return $this->explored($function, $scope, true, new BuiltObjectTrust());
    }

    /**
     * Explores code outside all classes that has the parameters and the preconditions of a function, `this` included.
     *
     * Its calls stand for whatever verified contracts allow, a call of the function itself too, so what holds on all
     * its paths follows from the contracts. The obligations are collected, not decided.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified function.
     * @param Stmt\Function_ $probe Function whose name-resolved body is explored; its own signature is not read.
     * @param TypeInterface $type Type of the value the body returns.
     * @param VerificationScope $scope Source declarations and verified callees.
     * @return ExplorationData Paths of the body.
     * @throws UnsupportedException When any stage leaves the supported subset.
     */
    public function probe(Stmt\Function_|Stmt\ClassMethod $function, Stmt\Function_ $probe, TypeInterface $type, VerificationScope $scope): ExplorationData
    {
        $prepared = $this->prepared($function, $probe, $scope, true, null);
        $loops = $this->loopResolver();
        $execution = $this->engine->analyse($probe->stmts, $prepared->signature->parameters, $type, $prepared->calls, $loops, $prepared->entry, $this->throwables($scope), $prepared->precondition);
        $nothing = new ExpressionData(SortEnum::Bool, SmtBuilder::true());

        return new ExplorationData(
            $prepared->signature,
            [...$prepared->signature->symbols, ...$this->heaps->symbols(), ...$prepared->calls?->symbols() ?? [], ...$loops->symbols()],
            SmtBuilder::and($prepared->precondition, $this->heaps->facts()),
            array_map(static fn (ReturnPointData $point): ReturnPathData => new ReturnPathData($point, $nothing), $execution->returns),
            array_map(static fn (ThrowPointData $point): ThrowPathData => new ThrowPathData($point, $nothing, null), $execution->throws),
            $execution->obligations,
            $prepared->entry,
            [AbstractionEnum::CalleeContracts],
        );
    }

    /**
     * Starts an analysis and reads what holds when its body is entered.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function whose signature and contracts apply.
     * @param Stmt\Function_|Stmt\ClassMethod $body Function whose statements are explored.
     * @param VerificationScope|null $scope Source declarations and verified callees, or null.
     * @param bool $complete Whether to introduce the state of all objects reachable from the parameters, used or not.
     * @param ClassTrustInterface|null $trust Decides which classes' objects are assumed well-formed; null uses classTrust().
     * @return PreparedAnalysisData Signature, contracts, entry state and precondition.
     * @throws UnsupportedException When any of these leaves the supported subset.
     */
    private function prepared(Stmt\Function_|Stmt\ClassMethod $function, Stmt\Function_|Stmt\ClassMethod $body, ?VerificationScope $scope, bool $complete, ?ClassTrustInterface $trust): PreparedAnalysisData
    {
        $this->engine->size()->begin();
        $this->contractCompiler->evaluation()->begin(SmtBuilder::true());
        $signatures = $scope === null ? $this->signatures : $this->signatures->withEnums($scope->classes()->enums())->withClasses($scope->classes());
        $self = $function instanceof Stmt\ClassMethod ? $scope?->declarations()->classOf($function) : null;
        foreach ([$this->engine->names(), $this->contractCompiler->names()] as $names) {
            $names->begin($scope?->classes()->enums(), $self, $scope?->classes()->constants());
        }
        $entry = $this->beginHeap($body, $scope, $trust);
        $calls = $scope === null ? null : $this->callResolver($scope, $body, $signatures);
        $this->contractCompiler->queries()->begin($calls, $function);
        $signature = $this->withReceiver($signatures->read($function, $this->engine->integers()), $function, $scope);
        if ($complete) {
            $this->heaps->describe(array_values(array_map(static fn (ExpressionData $parameter): TypeInterface => $parameter->sort, $signature->parameters)));
        }
        foreach ($signature->defaults as $name => $default) {
            $this->constant($default)->assignedTo($signature->parameters[$name]->sort);
        }
        $scope?->releases()?->assertHarmless($function, $signature, $this->modelsUsedBy($function, $scope));
        $contracts = $this->contracts->read($function);
        if ($function instanceof Stmt\ClassMethod) {
            $scope?->classes()->assertTransitionsChecked($function);
        }
        if ($entry === null && $contracts->modifies !== []) {
            throw new UnsupportedException('Unsupported modification target: the analysed source declares no class whose objects could change.');
        }
        if ($entry !== null) {
            $this->heaps->restrict($this->frameResolver()->resolve($contracts->modifies, $signature->parameters, $entry->next));
        }

        return new PreparedAnalysisData($signatures, $signature, $contracts, $entry, $calls, $this->precondition($signature, $contracts, $entry, $scope));
    }

    /**
     * Explores a function and compiles its contracts on every path.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Annotated function declaration.
     * @param VerificationScope|null $scope Source declarations and verified callees, or null.
     * @param bool $admission Whether to compile which results the contract admits besides the returned ones.
     * @param ClassTrustInterface|null $trust Decides which classes' objects are assumed well-formed; null uses classTrust().
     * @return ExplorationData Explored paths.
     * @throws UnsupportedException When any stage leaves the supported subset.
     */
    private function explored(Stmt\Function_|Stmt\ClassMethod $function, ?VerificationScope $scope, bool $admission, ?ClassTrustInterface $trust = null): ExplorationData
    {
        $prepared = $this->prepared($function, $function, $scope, $admission, $trust);
        [$signature, $contracts, $entry, $calls, $precondition] = [$prepared->signature, $prepared->contracts, $prepared->entry, $prepared->calls, $prepared->precondition];
        $abstracts = $this->implementedContracts($function, $scope);
        $compatibility = $this->compatibility($prepared->signatures, $scope);
        $this->assertEntryCompatible($compatibility, $abstracts, $signature, $contracts, $entry, $scope);
        $constructors = new ConstructorAnalysis($this->heaps, new DefaultInitialization($this->constant(...)));
        $construction = SignatureReader::isConstructor($function) ? $constructors->begin($function, $scope, $signature, $entry) : null;
        $inductive = $this->inductive->offsetExists($function);
        $loops = $inductive ? $this->loopResolver()->withCandidates() : $this->loopResolver();
        $variables = $construction === null ? $signature->parameters : [...$signature->parameters, 'this' => $construction->object];
        $execution = $this->engine->analyse($this->body($function), $variables, $signature->returnSort, $calls, $loops, $construction?->heap ?? $entry, $this->throwables($scope), $precondition);
        [$ensured, $clauses] = $this->ensured($signature, $contracts, $execution, $construction?->object);
        $exits = new ExitObligations($this->invariants());
        $exits->definedness($execution, $ensured);
        $exceptional = $this->exceptionalContract($contracts, $scope);
        $thrown = array_map(static fn (ThrowPointData $throw): ExpressionData => $exceptional->ensured($throw, $signature->parameters), $execution->throws);
        $exits->exceptions($execution, $exceptional, $thrown);
        $exits->invariants($execution, $signature, $construction?->object);
        $exits->transitions($execution, $signature);
        $this->recordCompatibility($compatibility, $execution, $abstracts, $signature, $entry, $scope);
        if ($construction !== null) {
            $constructors->record($execution, $construction);
            $precondition = SmtBuilder::and($precondition, $construction->fact);
        }
        $result = $admission && !$signature->returnSort instanceof VoidType && $construction === null
            ? new ExpressionData($signature->returnSort, $this->signatures->naming()->symbolFor($this->signatures->naming()->resultVariable()))
            : null;
        $admitted = $result === null ? array_fill(0, count($ensured), null) : $this->admitted($signature, $contracts, $execution, $result);
        $symbols = [...$signature->symbols, ...$this->heaps->symbols(), ...$calls?->symbols() ?? [], ...$loops->symbols(), ...($result === null ? [] : [$result->term => $result->sort->smtSort()])];

        return new ExplorationData(
            $signature,
            $symbols,
            SmtBuilder::and($precondition, $this->heaps->facts()),
            array_map(static fn (ReturnPointData $point, ExpressionData $condition, ?string $admits, array $terms): ReturnPathData => new ReturnPathData($point, $condition, $admits, $terms), $execution->returns, $ensured, $admitted, $clauses),
            array_map(static fn (ThrowPointData $point, ExpressionData $condition): ThrowPathData => new ThrowPathData($point, $condition, $exceptional->declared($point->exception)), $execution->throws, $thrown),
            $execution->obligations,
            $entry,
            [
                ...($calls?->hasAbstracted() === true ? [AbstractionEnum::CalleeContracts] : []),
                ...($loops->hasAbstracted() ? [AbstractionEnum::LoopInvariants] : []),
                ...($this->heaps->observes($signature->parameters) ? [AbstractionEnum::SuppliedObjects] : []),
                ...($this->engine->approximates() || $this->contractCompiler->evaluation()->approximates() ? [AbstractionEnum::OpenConversions] : []),
            ],
            $result,
            $construction?->object,
            !$inductive && $loops->offersCandidates(),
            $this->engine->operations(),
        );
    }

    /**
     * Starts the heap services of one analysis and returns the heap at entry.
     *
     * A heap is modelled only where the source declares classes, so functions of sources without classes keep
     * their solver constants.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function whose body is analysed.
     * @param VerificationScope|null $scope Source declarations, or null.
     * @param ClassTrustInterface|null $trust Decides which classes' objects are assumed well-formed; null uses classTrust().
     * @return HeapData|null Entry heap, or null where no object state is modelled.
     */
    private function beginHeap(Stmt\Function_|Stmt\ClassMethod $function, ?VerificationScope $scope, ?ClassTrustInterface $trust = null): ?HeapData
    {
        if ($scope?->classes()->hasClasses() !== true) {
            return $this->heaps->begin(null, null, null, []);
        }

        return $this->heaps->begin(
            $this->signatures->naming()->heapPrefix(),
            $function instanceof Stmt\ClassMethod ? $scope->declarations()->classOf($function) : null,
            $trust ?? $this->classTrust($scope),
            $this->modelsUsedBy($function, $scope),
        );
    }

    /**
     * Lists the classes whose objects a function may handle, by itself or through what it calls.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function.
     * @param VerificationScope $scope Source declarations.
     * @return list<ClassModelData> Models of the classes.
     */
    private function modelsUsedBy(Stmt\Function_|Stmt\ClassMethod $function, VerificationScope $scope): array
    {
        return $scope->classes()->modelsUsedBy($function, [...$scope->declarations()->callees($function), ...$scope->classes()->methodsCalledBy($function)]);
    }

    /**
     * Explains which guarantees of classes the analysis did not assume, since a result may be unknown for lack of them.
     *
     * @param VerificationScope|null $scope Source declarations, or null.
     * @return string Sentences preceded by a space, or an empty string when no guarantee was missing.
     */
    private function distrustHint(?VerificationScope $scope): string
    {
        $trust = $scope === null ? null : $this->classTrust($scope);

        return $trust instanceof ScopeClassTrust ? $trust->explain(array_map($scope->classes()->model(...), $this->heaps->distrusted())) : '';
    }

    /**
     * Adds the receiver of an instance method as the variable `this`: an existing object of the method's class, or a
     * case of its enum.
     *
     * @param SignatureData $signature Signature of the declared parameters.
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @param VerificationScope|null $scope Source declarations, or null.
     * @return SignatureData Signature whose parameters include `this` for instance methods.
     * @throws UnsupportedException When the method's class is not part of the verified source.
     */
    private function withReceiver(SignatureData $signature, Stmt\Function_|Stmt\ClassMethod $function, ?VerificationScope $scope): SignatureData
    {
        if (!$function instanceof Stmt\ClassMethod || $function->isStatic() || SignatureReader::isConstructor($function)) {
            return $signature;
        }

        $key = $scope?->declarations()->declaringClass($function) ?? throw new UnsupportedException('Unsupported instance method: its class is not part of a verified source.');
        $type = $scope->classes()->enums()->find($key) ?? $scope->classes()->receiverType($scope->classes()->model($key)->key);
        $symbol = $this->signatures->naming()->receiverSymbol();

        return new SignatureData(
            [...$signature->parameters, 'this' => new ExpressionData($type, $symbol)],
            [...$signature->symbols, $symbol => $type->smtSort()],
            [...$signature->domain, $type->domain($symbol, $this->engine->integers())],
            $signature->returnSort,
            $signature->declarations,
            $signature->returnDeclaration,
            $signature->defaults,
        );
    }

    /**
     * Creates the resolver abstracting the calls of one function body by verified callee contracts.
     *
     * @param VerificationScope $scope Source declarations and verified callees.
     * @param Stmt\Function_|Stmt\ClassMethod $function Function whose body is analysed.
     * @param SignatureReader $signatures Signature reader resolving the source's class types.
     * @return ContractCallResolver Resolver sharing this verifier's readers, semantics and contract compiler.
     */
    protected function callResolver(VerificationScope $scope, Stmt\Function_|Stmt\ClassMethod $function, SignatureReader $signatures): ContractCallResolver
    {
        return new ContractCallResolver($scope, $function, $signatures, $this->contracts, $this->engine->integers(), $this->clauses->all(...), $this->contractCompiler->heaps(), $this->constant(...), $this->frameResolver(), $this->invariants(), $this->engine->size(), $this->engine->names(), $this->engine->functions(), $this->contractCompiler->queries());
    }

    /**
     * Revokes verified results that assumed objects of a class well-formed whose trust the final results do not
     * establish, such as a class with a writing method that turned out not verified, and results that used a revoked
     * contract, until no result changes.
     *
     * @param VerificationScope $scope Source declarations and recorded results.
     * @param list<Stmt\Function_|Stmt\ClassMethod> $declarations Verified declarations.
     */
    public function settle(VerificationScope $scope, array $declarations): void
    {
        do {
            $trust = $this->classTrust($scope);
            $trust = $trust instanceof ScopeClassTrust ? $trust->settled() : $trust;
            $revoked = array_filter($declarations, fn (Stmt\Function_|Stmt\ClassMethod $function): bool => $this->revoke($scope, $trust, $function));
        } while ($revoked !== []);
    }

    /**
     * Revokes one verified result whose assumed well-formedness is not established.
     *
     * @param VerificationScope $scope Source declarations and recorded results.
     * @param ClassTrustInterface $trust Settled trust policy.
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified declaration.
     * @return bool True when the result was revoked.
     */
    private function revoke(VerificationScope $scope, ClassTrustInterface $trust, Stmt\Function_|Stmt\ClassMethod $function): bool
    {
        if ($scope->result($function)?->status !== VerificationStatus::Verified) {
            return false;
        }

        $distrusted = array_values(array_filter($scope->reliance($function), static fn (string $key): bool => !$trust->trusts($scope->classes()->model($key))));
        $revoked = array_values(array_filter($scope->dependencies($function), static fn (Stmt\Function_|Stmt\ClassMethod $callee): bool => $scope->result($callee)?->status !== VerificationStatus::Verified));
        $reason = match (true) {
            $distrusted !== [] => 'Relies on objects of ' . $scope->classes()->model($distrusted[0])->name . ' being well-formed, which its verified methods do not establish' . ($trust instanceof ScopeClassTrust ? ": {$trust->distrust($scope->classes()->model($distrusted[0]))}" : '') . '.',
            $revoked !== [] => 'Relies on the contract of ' . ($scope->result($revoked[0])?->name ?? $revoked[0]->name->toString()) . ', which is no longer verified.',
            default => null,
        };
        if ($reason === null) {
            return false;
        }

        $scope->record($function, ResultWriter::result($function, VerificationStatus::Unknown, $reason));

        return true;
    }

    /**
     * Creates the checker compiling class invariants.
     *
     * @return InvariantChecker Checker sharing the contract compiler.
     */
    protected function invariants(): InvariantChecker
    {
        return new InvariantChecker($this->contractCompiler);
    }

    /**
     * Creates the meaning of a function's Throws declarations.
     *
     * @param ContractsData $contracts Function contracts.
     * @param VerificationScope|null $scope Source declarations, or null, where only PHP's exceptions are known.
     * @return ExceptionalContract Permitted exceptions and their conditions.
     * @throws UnsupportedException When a declared class is not a supported exception.
     */
    private function exceptionalContract(ContractsData $contracts, ?VerificationScope $scope): ExceptionalContract
    {
        return new ExceptionalContract($contracts->throws, $this->throwables($scope), $this->clauses->all(...), $this->contractCompiler->heaps());
    }

    /**
     * Returns the exception classes a function may name.
     *
     * @param VerificationScope|null $scope Source declarations, or null, where only PHP's exceptions are known.
     * @return ThrowableRegistry Exception classes.
     */
    private function throwables(?VerificationScope $scope): ThrowableRegistry
    {
        return ($scope?->classes() ?? $this->classes([], ProjectEvidenceData::none()))->throwables();
    }

    /**
     * Creates the resolver turning declared modification targets into object identities.
     *
     * @return FrameResolver Resolver shared by verified functions and their call sites.
     */
    protected function frameResolver(): FrameResolver
    {
        return new FrameResolver();
    }

    /**
     * Creates the policy deciding which classes' objects are assumed well-formed.
     *
     * @param VerificationScope $scope Source declarations and recorded results.
     * @return ClassTrustInterface Trust policy; by default, classes whose writers are verified.
     */
    protected function classTrust(VerificationScope $scope): ClassTrustInterface
    {
        return new ScopeClassTrust($scope, $this->contracts);
    }

    /**
     * Returns the statements to explore: a constructor and a function without a return type return null when the body completes.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @return list<Stmt> Body statements.
     */
    private function body(Stmt\Function_|Stmt\ClassMethod $function): array
    {
        $statements = $function->stmts ?? [];

        return SignatureReader::isConstructor($function) || $function->returnType === null
            ? [...$statements, new Stmt\Return_(new Node\Expr\ConstFetch(new Node\Name('null')))]
            : $statements;
    }

    /**
     * Compiles a constant expression, such as the default of a property or parameter, and establishes that PHP can evaluate it.
     *
     * @param Node\Expr $expression Constant expression.
     * @return ExpressionData Compiled value, whose evaluation is safe.
     * @throws UnsupportedException When the expression is unsupported or may fail.
     */
    private function constant(Node\Expr $expression): ExpressionData
    {
        $value = $this->engine->constant($expression);

        return $value->isSafe() || $this->solver->check([], SmtBuilder::not($value->safe))->status === SolverStatus::Unsatisfiable
            ? $value->withoutSafety()
            : throw new UnsupportedException('Unsupported constant expression: it is not known to evaluate without an error or overflow.');
    }

    /**
     * Creates the reader of loop annotations; override to accept other tags.
     *
     * @return LoopContractReader Reader.
     */
    protected function loopContracts(): LoopContractReader
    {
        return new LoopContractReader();
    }

    /**
     * Creates the resolver abstracting the loops of one function body by their invariants and measures.
     *
     * @return ContractLoopResolver Resolver sharing this verifier's symbol naming and contract compiler.
     */
    protected function loopResolver(): ContractLoopResolver
    {
        return new ContractLoopResolver($this->loopContracts(), $this->signatures->naming(), $this->clauses->all(...), $this->clauses->expression(...), $this->invariants());
    }

    /**
     * Builds the feasible, well-defined precondition from parameter domains, declared refinements and preconditions.
     *
     * @param SignatureData $signature Symbolic signature.
     * @param ContractsData $contracts Function contracts.
     * @param HeapData|null $entry Entry heap the preconditions read, or null where no object state is modelled.
     * @param VerificationScope|null $scope Source declarations, or null.
     * @return string SMT precondition.
     * @throws UnsupportedException When the precondition may be undefined, is unsatisfiable or is undecided.
     */
    private function precondition(SignatureData $signature, ContractsData $contracts, ?HeapData $entry, ?VerificationScope $scope): string
    {
        $domain = SmtBuilder::and($this->domain($signature, $entry), $signature->refinement($signature->parameters));
        $requires = $this->contractCompiler->heaps()->within($entry, fn (): ExpressionData => $this->clauses->all($contracts->requires, $signature->parameters));
        $domain = SmtBuilder::and($domain, $this->heaps->facts());
        $symbols = [...$signature->symbols, ...$this->heaps->symbols()];
        $this->assertDefined($symbols, $domain, $requires, $scope);
        $precondition = SmtBuilder::and($domain, $requires->term);
        $feasibility = $this->solver->check($symbols, $precondition);

        return match ($feasibility->status) {
            SolverStatus::Satisfiable => $precondition,
            SolverStatus::Unsatisfiable => throw new UnsupportedException('Preconditions are unsatisfiable.'),
            SolverStatus::Unknown => throw new UnsupportedException('Precondition feasibility unknown. ' . $feasibility->diagnostic),
        };
    }

    /**
     * Builds what every call guarantees about the inputs regardless of the preconditions: parameter domains, existing
     * well-formed objects and the invariants of trusted classes.
     *
     * @param SignatureData $signature Symbolic signature.
     * @param HeapData|null $entry Entry heap, or null where no object state is modelled.
     * @return string Boolean SMT term.
     */
    private function domain(SignatureData $signature, ?HeapData $entry): string
    {
        $domain = SmtBuilder::and(...[...$signature->domain, $this->heaps->domain($signature->parameters, $entry)]);

        return $entry === null ? $domain : SmtBuilder::and($domain, ...array_map(fn (ExpressionData $parameter): string => $this->invariants()->assumed($parameter, $entry), array_values($signature->parameters)));
    }

    /**
     * Lists the interface methods with contracts that a method implements.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified declaration.
     * @param VerificationScope|null $scope Source declarations, or null.
     * @return list<Stmt\ClassMethod> Interface methods whose contracts the declaration must honour.
     */
    private function implementedContracts(Stmt\Function_|Stmt\ClassMethod $function, ?VerificationScope $scope): array
    {
        $implemented = $function instanceof Stmt\ClassMethod && $scope !== null ? $scope->classes()->implemented($function) : [];

        return array_values(array_filter($implemented, $this->contracts->hasContract(...)));
    }

    /**
     * Creates the checker relating implementations to the interface contracts they honour.
     *
     * @param SignatureReader $signatures Signature reader resolving the source's class types.
     * @return ContractCompatibility Checker sharing this verifier's readers and contract compiler.
     */
    protected function compatibility(SignatureReader $signatures, ?VerificationScope $scope): ContractCompatibility
    {
        return new ContractCompatibility($signatures, $this->contracts, $this->engine->integers(), $this->contractCompiler->heaps(), $this->clauses->all(...), $this->frameResolver(), $this->contractCompiler->queries(), $scope?->declarations());
    }

    /**
     * Requires an implementation to accept every call the interface contract allows and to change only what it allows.
     *
     * @param ContractCompatibility $compatibility Compatibility checker.
     * @param list<Stmt\ClassMethod> $abstracts Implemented interface methods with contracts.
     * @param SignatureData $signature Implementation signature, including `this`.
     * @param ContractsData $contracts Implementation contracts.
     * @param HeapData|null $entry Entry heap.
     * @throws UnsupportedException When compatibility cannot be established.
     */
    private function assertEntryCompatible(ContractCompatibility $compatibility, array $abstracts, SignatureData $signature, ContractsData $contracts, ?HeapData $entry, ?VerificationScope $scope): void
    {
        foreach ($abstracts as $abstract) {
            $heap = $entry ?? throw new UnsupportedException('Unsupported implementation: object state is not available.');
            $conflict = $compatibility->entryConflict($abstract, $signature, $contracts, $heap);
            $symbols = [...$signature->symbols, ...$this->heaps->symbols()];
            $check = $this->solver->check($symbols, SmtBuilder::and($this->domain($signature, $entry), $this->heaps->facts(), $conflict));
            if ($check->status !== SolverStatus::Unsatisfiable) {
                throw new UnsupportedException("Cannot establish contract compatibility with {$this->interfaceName($abstract, $scope)}: the implementation may require more or change more than it allows. {$check->diagnostic}");
            }
        }
    }

    /**
     * Records that the implementation ensures what the interface contracts promise at each return, and throws only
     * what they permit.
     *
     * @param ContractCompatibility $compatibility Compatibility checker.
     * @param ExecutionResultData $execution Explored body whose obligations receive the conditions.
     * @param list<Stmt\ClassMethod> $abstracts Implemented interface methods with contracts.
     * @param SignatureData $signature Implementation signature, including `this`.
     * @param HeapData|null $entry Entry heap.
     * @param VerificationScope|null $scope Source declarations, or null.
     */
    private function recordCompatibility(ContractCompatibility $compatibility, ExecutionResultData $execution, array $abstracts, SignatureData $signature, ?HeapData $entry, ?VerificationScope $scope): void
    {
        foreach ($abstracts as $abstract) {
            $permitted = $this->exceptionalContract($this->contracts->read($abstract), $scope);
            foreach ($execution->throws as $throw) {
                $execution->obligations->add(ObligationEnum::ContractCompatibility, $compatibility->throwViolation($abstract, $signature, $throw, $permitted, $entry ?? throw new \LogicException('No heap.')));
            }
            foreach ($execution->returns as $return) {
                $execution->obligations->add(ObligationEnum::ContractCompatibility, $compatibility->returnViolation($abstract, $signature, $return, $entry ?? throw new \LogicException('No heap.')));
            }
        }
    }

    /**
     * Names an implemented or overridden method for messages.
     *
     * @param Stmt\ClassMethod $abstract Interface or parent method.
     * @param VerificationScope|null $scope Source declarations, or null.
     * @return string Description such as `interface method area()`.
     */
    private function interfaceName(Stmt\ClassMethod $abstract, ?VerificationScope $scope): string
    {
        return ($scope?->declarations()->classOf($abstract) === null ? 'interface' : 'parent') . ' method ' . $abstract->name->toString() . '()';
    }

    /**
     * Requires the preconditions to be well-defined for every value allowed by the parameter types.
     *
     * @param array<string, string> $symbols Solver constants of the signature and entry heap.
     * @param string $domain Condition on typed inputs and the entry heap.
     * @param ExpressionData $requires Conjunction of the preconditions.
     * @param VerificationScope|null $scope Source declarations, or null.
     * @throws UnsupportedException When some typed input may make a precondition undefined.
     */
    private function assertDefined(array $symbols, string $domain, ExpressionData $requires, ?VerificationScope $scope): void
    {
        $undefined = $requires->isSafe() ? null : $this->solver->check($symbols, SmtBuilder::and($domain, SmtBuilder::not($requires->safe)));
        if ($undefined !== null && $undefined->status !== SolverStatus::Unsatisfiable) {
            throw new UnsupportedException(ResultWriter::unestablished(ObligationEnum::ContractDefinedness, diagnostic: (string) $undefined->diagnostic, hint: $this->distrustHint($scope)));
        }
    }

    /**
     * Compiles the conjunction of postconditions at each return; parameters keep their original values.
     *
     * @param SignatureData $signature Symbolic signature.
     * @param ContractsData $contracts Function contracts.
     * @param ExecutionResultData $execution Explored body.
     * @param ExpressionData|null $object Object a constructor creates, visible as `$this`; null for other functions.
     * @return array{list<ExpressionData>, list<array<string, string>>} Conjunction of the postconditions and the return declaration's refinements per return, in the order of $execution->returns, and the Boolean SMT term by postcondition.
     */
    private function ensured(SignatureData $signature, ContractsData $contracts, ExecutionResultData $execution, ?ExpressionData $object = null): array
    {
        $ensured = $clauses = [];
        foreach ($execution->returns as $return) {
            $scope = $signature->withResult($signature->parameters, $this->signatures->naming()->resultVariable(), $return->value);
            $scope = $object === null ? $scope : [...$scope, 'this' => $object];
            $compiled = $this->contractCompiler->heaps()->within($return->heap, fn (): array => $this->clauses->each($contracts->ensures, $scope), $return->path);
            $ensures = ContractClauses::conjunction($compiled);
            $ensured[] = new ExpressionData(SortEnum::Bool, SmtBuilder::and($signature->returnRefinement($return->value->term), $ensures->term), $ensures->safe);
            $clauses[] = array_combine(array_map(static fn (ContractExpressionData $ensures): string => $ensures->text, $contracts->ensures), array_map(static fn (ExpressionData $clause): string => $clause->term, $compiled));
        }

        return [$ensured, $clauses];
    }

    /**
     * Builds, for each return, the condition that the contract admits a result in the object state of that return.
     *
     * @param SignatureData $signature Symbolic signature.
     * @param ContractsData $contracts Function contracts.
     * @param ExecutionResultData $execution Explored body.
     * @param ExpressionData $result Any value of the return type.
     * @return list<string> Boolean SMT terms in the order of $execution->returns.
     */
    private function admitted(SignatureData $signature, ContractsData $contracts, ExecutionResultData $execution, ExpressionData $result): array
    {
        $returns = array_map(static fn (ReturnPointData $return): ReturnPointData => new ReturnPointData($return->path, $result, $return->heap), $execution->returns);
        [$conditions] = $this->ensured($signature, $contracts, new ExecutionResultData($returns, $execution->obligations, []));
        $domain = $result->sort->domain($result->term, $this->engine->integers());

        return array_map(static fn (ExpressionData $condition): string => SmtBuilder::and($domain, $condition->safe, $condition->term), $conditions);
    }
}
