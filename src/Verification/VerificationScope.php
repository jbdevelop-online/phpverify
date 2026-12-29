<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ClassModelData;
use PHPVerify\Contract\ClassRegistry;
use PHPVerify\Contract\SignatureReader;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Declarations analysed together and the results of those already verified, whose contracts calls may rely on.
 */
final class VerificationScope
{
    /** @var array<int, VerificationResult> */
    private array $results = [];

    /** @var array<int, list<string>> */
    private array $reliance = [];

    /** @var array<int, array<int, Stmt\Function_|Stmt\ClassMethod>> */
    private array $dependencies = [];

    private Stmt\Function_|Stmt\ClassMethod|null $current = null;

    /** @var array<int, array{Stmt\Function_|Stmt\ClassMethod, array<int, true>}> */
    private array $blocked = [];

    /**
     * @param DeclarationRegistry $declarations Declarations calls are resolved against.
     * @param ClassRegistry $classes Classes whose objects the source's functions may use.
     * @param ForeignWrites $foreignWrites What code of the source may do to objects of any class.
     * @param ReleaseChecker|null $releases What releasing an object of unknown class may do; null for a source without destructors.
     */
    public function __construct(private readonly DeclarationRegistry $declarations, private readonly ClassRegistry $classes = new ClassRegistry([]), private readonly ForeignWrites $foreignWrites = new ForeignWrites(), private readonly ?ReleaseChecker $releases = null) {}

    /**
     * Returns what code of the source, whichever class it is in, may do to objects of any class.
     *
     * @return ForeignWrites Such code, by the class it concerns.
     */
    public function foreignWrites(): ForeignWrites
    {
        return $this->foreignWrites;
    }

    /**
     * Returns what tells whether releasing an object of unknown class is harmless.
     *
     * @return ReleaseChecker|null Checker, or null for a source without destructors.
     */
    public function releases(): ?ReleaseChecker
    {
        return $this->releases;
    }

    /**
     * Returns the classes of the source.
     *
     * @return ClassRegistry Class registry.
     */
    public function classes(): ClassRegistry
    {
        return $this->classes;
    }

    /**
     * Returns the declarations of the source.
     *
     * @return DeclarationRegistry Call resolution index.
     */
    public function declarations(): DeclarationRegistry
    {
        return $this->declarations;
    }

    /**
     * Returns the constructor whose verification establishes the initial state of a class's objects.
     *
     * @param ClassModelData $class Class.
     * @return Stmt\ClassMethod|null Declared or implicit constructor, or null when neither is known.
     */
    public function constructor(ClassModelData $class): ?Stmt\ClassMethod
    {
        return $class->methods['__construct'] ?? $this->declarations->implicitConstructor($class->key);
    }

    /**
     * Lists the constructors a declaration's verification may rely on, so that they can be verified first.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Declaration.
     * @return list<Stmt\ClassMethod> Constructors, declared or implicit, of the supported classes it may handle, other than the declaration itself and, for a constructor, those of subclasses, which may call it.
     */
    public function constructorsUsedBy(Stmt\Function_|Stmt\ClassMethod $function): array
    {
        $class = $function instanceof Stmt\ClassMethod && SignatureReader::isConstructor($function) ? $this->declarations->classOf($function) : null;
        $calling = $class === null ? [] : $this->classes->hierarchy()->descendants($class);
        $classes = array_filter($this->classes->classesUsedBy($function), static fn (ClassModelData $used): bool => !in_array($used->key, $calling, true));
        $constructors = array_values(array_map($this->constructor(...), $classes));

        return array_values(array_filter($constructors, static fn (?Stmt\ClassMethod $constructor): bool => $constructor !== null && $constructor !== $function));
    }

    /**
     * Tells whether a declaration is an implicit constructor, which no source declares.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Declaration.
     * @return bool False for everything the source declares.
     */
    public function isImplicit(Stmt\Function_|Stmt\ClassMethod $function): bool
    {
        return $function instanceof Stmt\ClassMethod && $this->declarations->implicitConstructor($this->declarations->classOf($function) ?? '') === $function;
    }

    /**
     * Returns the recorded result of a declaration.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Declaration.
     * @return VerificationResult|null Result, or null when the declaration has not been verified yet.
     */
    public function result(Stmt\Function_|Stmt\ClassMethod $function): ?VerificationResult
    {
        $result = $this->results[spl_object_id($function)] ?? null;
        if ($this->current !== null && $result?->status !== VerificationStatus::Verified) {
            $this->blocked[spl_object_id($this->current)][1][spl_object_id($function)] = true;
        }

        return $result;
    }

    /**
     * Runs the verification of one declaration, remembering which unverified results it asks for.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Declaration being verified.
     * @param \Closure(): VerificationResult $verification Verification to run.
     * @return VerificationResult Its result.
     */
    public function verifying(Stmt\Function_|Stmt\ClassMethod $function, \Closure $verification): VerificationResult
    {
        $this->current = $function;
        $this->blocked[spl_object_id($function)] = [$function, []];
        unset($this->dependencies[spl_object_id($function)], $this->reliance[spl_object_id($function)]);
        try {
            return $verification();
        } finally {
            $this->current = null;
        }
    }

    /**
     * Lists the declarations that are unknown although a result their verification missed is verified by now.
     *
     * A verified declaration relies only on results verified before it, so verifying these again cannot make
     * declarations establish each other.
     *
     * @return list<Stmt\Function_|Stmt\ClassMethod> Declarations to verify again, in the order of their verification.
     */
    public function unblocked(): array
    {
        $unknown = array_filter($this->blocked, fn (array $entry, int $id): bool => ($this->results[$id] ?? null)?->status === VerificationStatus::Unknown
            && array_filter(array_keys($entry[1]), fn (int $missed): bool => ($this->results[$missed] ?? null)?->status === VerificationStatus::Verified) !== [], ARRAY_FILTER_USE_BOTH);

        return array_values(array_column($unknown, 0));
    }

    /**
     * Records the classes whose objects a declaration's verification assumed well-formed.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified declaration.
     * @param list<string> $classes Lower-case fully qualified class names.
     */
    public function rely(Stmt\Function_|Stmt\ClassMethod $function, array $classes): void
    {
        $this->reliance[spl_object_id($function)] = array_values(array_unique($classes));
    }

    /**
     * Lists the classes whose objects a declaration's verification assumed well-formed.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified declaration.
     * @return list<string> Lower-case fully qualified class names.
     */
    public function reliance(Stmt\Function_|Stmt\ClassMethod $function): array
    {
        return $this->reliance[spl_object_id($function)] ?? [];
    }

    /**
     * Records that a declaration's verification relied on another declaration's verified contract.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Declaration being verified.
     * @param Stmt\Function_|Stmt\ClassMethod $callee Declaration whose contract it used.
     */
    public function depend(Stmt\Function_|Stmt\ClassMethod $function, Stmt\Function_|Stmt\ClassMethod $callee): void
    {
        $this->dependencies[spl_object_id($function)][spl_object_id($callee)] = $callee;
    }

    /**
     * Lists the declarations whose verified contracts a declaration's verification used.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified declaration.
     * @return list<Stmt\Function_|Stmt\ClassMethod> Callees, constructors and methods it relied on.
     */
    public function dependencies(Stmt\Function_|Stmt\ClassMethod $function): array
    {
        return array_values($this->dependencies[spl_object_id($function)] ?? []);
    }

    /**
     * Forgets the results of declarations about to be verified again, so that each is judged like one not yet verified
     * and not by an outcome that may change.
     *
     * @param list<Stmt\Function_|Stmt\ClassMethod> $functions Declarations.
     */
    public function forget(array $functions): void
    {
        foreach ($functions as $function) {
            unset($this->results[spl_object_id($function)]);
        }
    }

    /**
     * Records the result of a declaration's verification.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified declaration.
     * @param VerificationResult $result Its result.
     */
    public function record(Stmt\Function_|Stmt\ClassMethod $function, VerificationResult $result): void
    {
        $this->results[spl_object_id($function)] = $result;
    }
}
