<?php

declare(strict_types=1);

namespace PHPVerify;

use PhpParser\Error;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Contract\Data\ProjectEvidenceData;
use PHPVerify\Project\Data\FileResultData;
use PHPVerify\Project\Data\SourceFileData;
use PHPVerify\Project\Data\VerifiedDeclarationData;
use PHPVerify\Project\Data\VerifiedFileData;
use PHPVerify\Project\Data\VerifiedProjectData;
use PHPVerify\Project\DeclarationIndex;
use PHPVerify\Project\ProjectSource;
use PHPVerify\Project\SourceFile;
use PHPVerify\Project\SourceReader;
use PHPVerify\Solver\Solver;
use PHPVerify\Verification\Data\ExplorationData;
use PHPVerify\Verification\VerificationScope;

/**
 * Verifies every annotated function and method of one PHP source string, or of several files using each other.
 */
readonly class SourceVerifier
{
    private SourceReader $reader;
    private FunctionVerifier $functions;

    /**
     * @param Solver $solver Decides verification conditions.
     * @param Parser|null $parser Source parser; null uses the host PHP version.
     * @param FunctionVerifier|null $functions Function verifier; null uses the default with $parser and $solver.
     */
    public function __construct(Solver $solver, ?Parser $parser = null, ?FunctionVerifier $functions = null)
    {
        $parser ??= $this->defaultParser();
        $this->reader = new SourceReader($parser);
        $this->functions = $functions ?? new FunctionVerifier($parser, $solver);
    }

    /**
     * Verifies all annotated declarations in the source, each callee before its callers.
     *
     * An unqualified call in a namespace of a function the source does not declare is unknown, since other code may declare it.
     *
     * @param string $source PHP source code.
     * @return list<VerificationResult> One result per annotated declaration, in source order.
     * @throws Error When the source is not valid PHP.
     */
    public function verify(string $source): array
    {
        $read = $this->read([new SourceFileData('', $source)]);

        return $read->files[0]->error === null ? $this->verifiedSource($read)->files[0]->results()->results : throw $read->files[0]->error;
    }

    /**
     * Verifies all annotated declarations of several files, whose contracts may be used across files.
     *
     * Each file is parsed on its own. A file that cannot be parsed contributes no declarations, so whatever
     * depends on it is unknown; the other files are still verified. Nothing is known about other code, see {@see verify()}.
     *
     * @param iterable<SourceFileData> $files Files of the project.
     * @return list<FileResultData> Results per file, in the given order.
     */
    public function verifyProject(iterable $files): array
    {
        return array_map(static fn (VerifiedFileData $file): FileResultData => $file->results(), $this->verifiedProject($files)->files);
    }

    /**
     * Verifies several files like {@see verifyProject()} and keeps their declarations, so that verified ones can be explored.
     *
     * @param iterable<SourceFileData> $files Files of the project.
     * @param ProjectEvidenceData|null $outside What is known about the functions that code outside these files declares; null when nothing is.
     * @return VerifiedProjectData Declarations and results per file, in the given order.
     */
    public function verifiedProject(iterable $files, ?ProjectEvidenceData $outside = null): VerifiedProjectData
    {
        return $this->verifiedSource($this->read($files), $outside);
    }

    /**
     * Reads files, so that their names are known before other code is searched for them.
     *
     * @param iterable<SourceFileData> $files Files of the project.
     * @return ProjectSource Source for {@see verifiedSource()}.
     */
    public function read(iterable $files): ProjectSource
    {
        return ProjectSource::read($files, $this->reader);
    }

    /**
     * Verifies a source like {@see verifiedProject()}.
     *
     * @param ProjectSource $source Files read by {@see read()}, which are changed by it and cannot be verified again.
     * @param ProjectEvidenceData|null $outside What is known about the functions that code outside these files declares; null when nothing is.
     * @return VerifiedProjectData Declarations and results per file, in the given order.
     */
    public function verifiedSource(ProjectSource $source, ?ProjectEvidenceData $outside = null): VerifiedProjectData
    {
        $index = new DeclarationIndex($source, $outside ?? ProjectEvidenceData::none());
        $scope = $this->verifyNodes($index->nodes(), $index->outside(), $source->files);
        $relevant = array_fill_keys(array_map(spl_object_id(...), $source->relevant), true);

        return new VerifiedProjectData(array_map(
            fn (SourceFile $file): VerifiedFileData => new VerifiedFileData($file->file->path, isset($relevant[spl_object_id($file)]) ? $this->declarationsOf($file->nodes(), $scope) : [], $file->error?->getMessage()),
            $source->files,
        ), $scope);
    }

    /**
     * Explores the symbolic paths of a verified declaration.
     *
     * @param VerifiedDeclarationData $declaration Declaration of $project.
     * @param VerifiedProjectData $project Verified project.
     * @return ExplorationData Paths of the declaration.
     * @throws UnsupportedException When the declaration is not verified or cannot be explored.
     */
    public function explore(VerifiedDeclarationData $declaration, VerifiedProjectData $project): ExplorationData
    {
        return $declaration->result->status === VerificationStatus::Verified
            ? $this->functions->explore($declaration->function, $project->scope)
            : throw new UnsupportedException("{$declaration->result->declaration()} is not verified.");
    }

    /**
     * Explores the symbolic paths of a declaration that is not verified.
     *
     * Only a violation may be concluded from them, and only for objects that verified constructors and methods build.
     *
     * @param VerifiedDeclarationData $declaration Declaration of $project.
     * @param VerifiedProjectData $project Verified project.
     * @return ExplorationData Paths of the declaration.
     * @throws UnsupportedException When the declaration cannot be explored.
     */
    public function exploreUnverified(VerifiedDeclarationData $declaration, VerifiedProjectData $project): ExplorationData
    {
        return $this->functions->exploreForBuiltObjects($declaration->function, $project->scope);
    }

    /**
     * Explores code that calls a verified declaration and others of the project as code outside all classes does.
     *
     * @param VerifiedDeclarationData $declaration Declaration of $project, whose parameters and preconditions the code has.
     * @param VerifiedProjectData $project Verified project.
     * @param Stmt\Function_ $probe Function whose name-resolved body is explored.
     * @param TypeInterface $type Type of the value the body returns.
     * @return ExplorationData Paths of the body, on which calls stand for what the contracts allow.
     * @throws UnsupportedException When the declaration is not verified or the code cannot be explored.
     */
    public function probe(VerifiedDeclarationData $declaration, VerifiedProjectData $project, Stmt\Function_ $probe, TypeInterface $type): ExplorationData
    {
        return $declaration->result->status === VerificationStatus::Verified
            ? $this->functions->probe($declaration->function, $probe, $type, $project->scope)
            : throw new UnsupportedException("{$declaration->result->declaration()} is not verified.");
    }

    /**
     * Verifies the annotated declarations among nodes that may use each other's contracts, and the implicit constructors they rely on.
     *
     * All of them are verified, repeated and settled alike, so that no result outlives one it relies on, and name what they assume.
     *
     * @param list<Node> $nodes Name-resolved top-level nodes.
     * @param ProjectEvidenceData $outside What is known about other code. Functions it only assumes to be undeclared are named in the results.
     * @param list<SourceFile> $files All files of the source.
     * @return VerificationScope Scope holding the settled results.
     */
    private function verifyNodes(array $nodes, ProjectEvidenceData $outside, array $files): VerificationScope
    {
        $scope = $this->functions->scope($nodes, $outside, $files);
        $obligations = $this->calleesFirst($this->annotated($nodes, $scope), $scope);
        $pending = $obligations;
        while ($pending !== []) {
            foreach ($pending as $function) {
                $scope->record($function, $scope->verifying($function, fn (): VerificationResult => $this->functions->verify($function, $scope)));
            }
            $pending = $scope->unblocked();
            $scope->forget($pending);
        }
        $this->functions->settle($scope, $obligations);
        foreach ($outside->isAssumed() ? $obligations : [] as $function) {
            $scope->record($function, $scope->result($function)?->assuming($this->functions->assumedUndeclared($function, $scope)) ?? throw new \LogicException('Declaration was not verified.'));
        }

        return $scope;
    }

    /**
     * Lists the annotated declarations among nodes with their results, naming the class of each method.
     *
     * @param list<Node> $nodes Name-resolved top-level nodes.
     * @param VerificationScope $scope Scope holding the results.
     * @return list<VerifiedDeclarationData> Declarations in source order.
     */
    private function declarationsOf(array $nodes, VerificationScope $scope): array
    {
        $finder = new NodeFinder();
        $classes = $nested = [];
        foreach ($finder->findInstanceOf($nodes, FunctionLike::class) as $outer) {
            foreach ($finder->findInstanceOf($outer->getStmts() ?? [], FunctionLike::class) as $inner) {
                $nested[spl_object_id($inner)] = true;
            }
        }
        foreach ($finder->findInstanceOf($nodes, Stmt\ClassLike::class) as $class) {
            foreach ($class->getMethods() as $method) {
                $classes[spl_object_id($method)] = $class;
            }
        }

        return array_map(
            fn (Stmt\Function_|Stmt\ClassMethod $function): VerifiedDeclarationData => new VerifiedDeclarationData(
                $function,
                $classes[spl_object_id($function)] ?? null,
                ($scope->result($function) ?? throw new \LogicException('Declaration was not verified.'))
                    ->inClass(($classes[spl_object_id($function)] ?? null)?->namespacedName?->toString()),
                isset($nested[spl_object_id($function)]),
            ),
            $this->annotated($nodes, $scope),
        );
    }

    /**
     * Creates the parser used when none is injected.
     *
     * @return Parser Parser for the running PHP version.
     */
    protected function defaultParser(): Parser
    {
        return (new ParserFactory())->createForHostVersion();
    }

    /**
     * Orders annotated declarations so that every annotated callee, and every constructor a declaration relies on, precedes its callers.
     *
     * The callees of a method call are approximated by name, so an order may place a caller too early; it is then
     * verified again once its callee is. On a real call cycle no callee is ever verified first, so recursive
     * calls give unknown.
     *
     * @param list<Stmt\Function_|Stmt\ClassMethod> $annotated Annotated declarations in source order.
     * @param VerificationScope $scope Scope resolving calls.
     * @return list<Stmt\Function_|Stmt\ClassMethod> Declarations in verification order, implicit constructors included.
     */
    protected function calleesFirst(array $annotated, VerificationScope $scope): array
    {
        $order = [];
        $visited = [];
        $visit = function (Stmt\Function_|Stmt\ClassMethod $function) use (&$visit, &$order, &$visited, $scope): void {
            if (isset($visited[spl_object_id($function)])) {
                return;
            }

            $visited[spl_object_id($function)] = true;
            $callees = [...$scope->declarations()->callees($function), ...$scope->constructorsUsedBy($function), ...$scope->classes()->methodsCalledBy($function)];
            foreach ($callees as $callee) {
                if ($this->functions->hasContract($callee)) {
                    $visit($callee);
                }
            }

            $order[] = $function;
        };
        array_map($visit, $annotated);

        return $order;
    }

    /**
     * Lists the functions and methods declaring contracts, and those without one that may break a transition of their class.
     *
     * @param list<Node> $nodes Name-resolved top-level nodes.
     * @param VerificationScope $scope Scope resolving the classes of methods.
     * @return list<Stmt\Function_|Stmt\ClassMethod> Distinct declarations in source order.
     */
    private function annotated(array $nodes, VerificationScope $scope): array
    {
        $declarations = (new NodeFinder())->find(
            $nodes,
            fn (Node $node): bool => ($node instanceof Stmt\Function_ || $node instanceof Stmt\ClassMethod) && ($this->functions->hasContract($node) || $this->functions->escapesTransitions($node, $scope)),
        );

        return array_values(array_column(array_map(static fn (Node $node): array => [spl_object_id($node), $node], $declarations), 1, 0));
    }
}
