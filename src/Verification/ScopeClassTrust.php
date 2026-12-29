<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ClassModelData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Enum\VisibilityEnum;
use PHPVerify\Analysis\Heap\ClassTrustInterface;
use PHPVerify\Analysis\Heap\PropertyWriteScanner;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Contract\SignatureReader;
use PHPVerify\VerificationStatus;

/**
 * Trusts the classes of one source whose objects only verified code can make ill-formed.
 *
 * A class is trusted when its constructor is verified, or, without one, when its property defaults establish what a
 * constructor must, and every other method that may write its properties declares a contract that is verified. The
 * same holds for the classes it extends, for its subclasses, whose objects may be used as its own, and for the classes
 * sharing its protected properties. Neither may other code of the source write private properties of its objects or
 * create objects without their constructor, as ForeignWrites tells. While a source is being verified, a
 * writer not yet verified is presumed verified; SourceVerifier settles the presumption once every result is known.
 */
class ScopeClassTrust implements ClassTrustInterface
{
    /** @var array<string, list<Stmt\ClassMethod>> */
    private array $writers = [];

    /** Reasons an explanation gives; the others are only counted. */
    private const int NAMED = 3;

    /**
     * @param VerificationScope $scope Source declarations and recorded results.
     * @param ContractReader $contracts Reader telling which methods declare contracts.
     * @param PropertyWriteScanner $writes Scanner finding methods that may write properties.
     */
    public function __construct(
        private readonly VerificationScope $scope,
        private readonly ContractReader $contracts,
        private readonly PropertyWriteScanner $writes = new PropertyWriteScanner(),
        private readonly bool $settled = false,
    ) {}

    /**
     * Returns a policy that no longer presumes writers not yet verified to be verified.
     *
     * @return self Policy judging by the recorded results only.
     */
    public function settled(): self
    {
        return new self($this->scope, $this->contracts, $this->writes, true);
    }

    /** @inheritDoc */
    public function trusts(ClassModelData $class): bool
    {
        foreach ($this->reasons($class) as $reason) {
            return false;
        }

        return true;
    }

    /**
     * Explains why objects of a class may not be assumed well-formed.
     *
     * @param ClassModelData $class Class of the objects.
     * @return string|null The first reasons and how many more there are, or null when the class is trusted.
     */
    public function distrust(ClassModelData $class): ?string
    {
        $reasons = iterator_to_array($this->reasons($class), false);

        $more = count($reasons) - self::NAMED;

        return $reasons === [] ? null : implode('; ', array_slice($reasons, 0, self::NAMED)) . ($more > 0 ? "; and {$more} more reasons" : '');
    }

    /**
     * Lists the declarations whose verification makes objects of a class well-formed.
     *
     * @param ClassModelData $class Class of the objects.
     * @return list<Stmt\ClassMethod> The constructors, declared or implicit, of the class and its subclasses, and every other method that may write its properties.
     */
    public function establishing(ClassModelData $class): array
    {
        $constructors = array_map($this->scope->constructor(...), $this->created($class));

        return [...array_values(array_filter($constructors)), ...$this->writers($class)];
    }

    /**
     * Lists the known classes whose constructors create the objects of a class.
     *
     * @param ClassModelData $class Class.
     * @return list<ClassModelData> The class and its known subclasses that are not abstract.
     */
    private function created(ClassModelData $class): array
    {
        $classes = [$class, ...$class->ids === null ? [] : $this->scope->classes()->descendants($class->key)];

        return array_values(array_filter($classes, fn (ClassModelData $created): bool => !$created->declaration->isAbstract() || ($created === $class && $this->scope->classes()->hierarchy()->unseenSubclass($class->key) !== null)));
    }

    /**
     * Lists the methods that may write properties of a class's objects after or besides their construction.
     *
     * @param ClassModelData $class Class.
     * @return list<Stmt\ClassMethod> Methods of the classes having access, those of their traits included; constructors only if they write other objects.
     */
    private function writers(ClassModelData $class): array
    {
        if (!isset($this->writers[$class->key])) {
            $hierarchy = $this->scope->classes()->hierarchy();
            $methods = [];
            foreach ($this->accessing($class) as $accessing) {
                $sources = [$hierarchy->declaration($accessing), ...$hierarchy->traits($accessing) ?? []];
                foreach (array_merge(...array_map(static fn (?Stmt\ClassLike $source): array => $source?->getMethods() ?? [], $sources)) as $method) {
                    if (SignatureReader::isConstructor($method) ? $this->writes->writesOthers($method) && $accessing !== $class->key : $this->writes->writes($method)) {
                        $methods[spl_object_id($method)] = $method;
                    }
                }
            }
            $this->writers[$class->key] = array_values($methods);
        }

        return $this->writers[$class->key];
    }

    /**
     * Lists the classes whose code may write properties of a class's objects that are not writable from everywhere.
     *
     * @param ClassModelData $class Class.
     * @return list<string> The class, those it extends and all that inherit a protected property from one of these, by lower-case name.
     */
    private function accessing(ClassModelData $class): array
    {
        $classes = array_map(static fn (ClassModelData $ancestor): string => $ancestor->key, $class->lineage());
        foreach ($class->slots() as $property) {
            if ($property->setVisibility === VisibilityEnum::Protected) {
                $classes = [...$classes, ...$this->scope->classes()->hierarchy()->descendants($property->owner)];
            }
        }

        return array_values(array_unique($classes));
    }

    /**
     * Lists the reasons why code that is not known may change or create objects of a class.
     *
     * @param ClassModelData $class Class.
     * @return iterable<string> Reasons as clauses.
     */
    private function unknownCode(ClassModelData $class): iterable
    {
        $hierarchy = $this->scope->classes()->hierarchy();
        foreach ($this->accessing($class) as $accessing) {
            if ($hierarchy->traits($accessing) === null) {
                yield "{$hierarchy->declaration($accessing)?->namespacedName?->toString()} uses a trait the analysed source does not declare exactly once";
            }
        }
        foreach ($class->slots() as $property) {
            $unseen = $property->setVisibility === VisibilityEnum::Protected ? $hierarchy->unseenAccess($property->owner) : null;
            if ($unseen !== null) {
                yield "another subclass of {$hierarchy->declaration($property->owner)?->namespacedName?->toString()} may write its protected property \${$property->name}: {$unseen}";
            }
            foreach ($property->externallyMutable || $class->ids === null ? [] : $this->scope->classes()->descendants($class->key) as $subclass) {
                if ($subclass->property($property->name)?->slot() === $property->slot() && $subclass->property($property->name)->externallyMutable) {
                    yield "its subclass {$subclass->name} lets any code write \${$property->name}";
                }
            }
        }
        $constructor = $this->scope->constructor($class);
        $replacing = $constructor === null ? null : $hierarchy->unseenOverride($class->key, '__construct');
        if ($constructor !== null && $replacing !== null && !$constructor->isFinal() && !$constructor->isPrivate() && !($this->isDefaulted($class) && !$this->isRestricted($class))) {
            yield "a subclass that is not analysed may replace its constructor, which is not final: {$replacing}";
        }
    }

    /**
     * Explains which classes' objects were not assumed well-formed, naming those with the same reasons together.
     *
     * @param list<ClassModelData> $classes Classes an analysis could not rely on.
     * @return string Sentences preceded by a space, or an empty string when all of them are trusted.
     */
    public function explain(array $classes): string
    {
        $reasons = [];
        foreach ($classes as $class) {
            $reason = $this->distrust($class);
            if ($reason !== null) {
                $reasons[$reason][] = $class->name;
            }
        }

        return implode('', array_map(static fn (string $reason, array $names): string => ' Objects of ' . implode(', ', $names) . " are not assumed well-formed: {$reason}.", array_keys($reasons), $reasons));
    }

    /**
     * Lists the reasons to distrust a class.
     *
     * @param ClassModelData $class Class of the objects.
     * @return iterable<string> Reasons; that the constructor has no result yet is named only on its own, since it may just come later.
     */
    private function reasons(ClassModelData $class): iterable
    {
        $others = false;
        $foreign = $this->scope->foreignWrites()->reason($class->key, $class->declaration);
        if ($foreign !== null) {
            $others = true;
            yield $foreign;
        }
        foreach ($this->unknownCode($class) as $reason) {
            $others = true;
            yield $reason;
        }
        foreach ($class->slots() as $property) {
            if ($property->readonly && $property->setVisibility === VisibilityEnum::Public && ($class->hasInvariants() || $property->refinements !== [])) {
                $others = true;
                yield "any code may clone an object with another value of its public(set) property \${$property->name}";
            }
        }
        foreach ($this->writers($class) as $method) {
            if ($this->unverified($method)) {
                $others = true;
                $declaring = $this->scope->declarations()->classOf($method);
                yield 'method ' . ($declaring === $class->key || $declaring === null ? '' : "{$this->scope->classes()->receiverType($declaring)->name()}::") . "{$method->name->toString()} may write properties and is not verified";
            }
        }
        foreach ($this->created($class) as $created) {
            $reason = $this->unestablished($created, $others);
            if ($reason !== null) {
                yield $created === $class ? $reason : "its subclass {$created->name}: {$reason}";
            }
        }
    }

    /**
     * Explains why creating an object of a class may leave it ill-formed.
     *
     * @param ClassModelData $class Class that is created.
     * @param bool $others Whether there are other reasons to distrust it, so that a missing result need not be named.
     * @return string|null Reason as a clause, or null when its constructor or its property defaults establish the state.
     */
    private function unestablished(ClassModelData $class, bool $others): ?string
    {
        $constructor = $this->scope->constructor($class);
        $declared = array_filter($class->lineage(), static fn (ClassModelData $ancestor): bool => isset($ancestor->methods['__construct'])) !== [];
        $result = $constructor === null ? null : $this->scope->result($constructor);

        return match (true) {
            !$declared && !$this->isDefaulted($class) => 'it has no constructor initializing every property',
            !$declared && !$this->isRestricted($class) => null,
            $constructor === null || !$this->contracts->hasContract($constructor) => 'its constructor has no contract',
            $result === null => $others ? null : ($declared ? 'its constructor is recursive or not yet verified' : 'it has no constructor and its property defaults are not yet verified'),
            !$declared && $result->status !== VerificationStatus::Verified => 'it has no constructor and its property defaults are not verified: ' . rtrim($result->message, '.'),
            $result->status !== VerificationStatus::Verified => "its constructor is {$result->status->value}",
            default => null,
        };
    }

    /**
     * Tells whether the defaults of a class initialize every property.
     *
     * @param ClassModelData $class Class without a constructor.
     * @return bool False when some property has no default.
     */
    private function isDefaulted(ClassModelData $class): bool
    {
        return array_filter($class->slots(), static fn (PropertyModelData $property): bool => $property->default === null) === [];
    }

    /**
     * Tells whether well-formed objects of a class satisfy more than the property types PHP enforces.
     *
     * @param ClassModelData $class Class.
     * @return bool True when it declares an invariant or refines a property.
     */
    private function isRestricted(ClassModelData $class): bool
    {
        return $class->hasInvariants() || array_filter($class->slots(), static fn (PropertyModelData $property): bool => $property->refinements !== []) !== [];
    }

    /**
     * Tells whether a writing method may leave objects ill-formed: it has no contract, or its result is not
     * verified, or, once settled, it has no result.
     *
     * @param Stmt\ClassMethod $method Writing method.
     * @return bool True when the method is not, or not presumed, verified.
     */
    private function unverified(Stmt\ClassMethod $method): bool
    {
        $result = $this->scope->result($method);

        return !$this->contracts->hasContract($method)
            || ($result === null ? $this->settled : $result->status !== VerificationStatus::Verified);
    }
}
