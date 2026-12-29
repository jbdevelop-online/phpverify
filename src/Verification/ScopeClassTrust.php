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
use PHPVerify\VerificationStatus;

/**
 * Trusts the classes of one source whose objects only verified code can make ill-formed.
 *
 * A class is trusted when its constructor is verified, or, without one, when its property defaults establish what a
 * constructor must, and every other method of the class that may write properties declares a contract that is
 * verified. No class is trusted when code of the source may write private properties from anywhere
 * or create objects without their constructor, as ForeignWriteScanner finds it. While a source is being verified, a
 * writer not yet verified is presumed verified; SourceVerifier settles the presumption once every result is known.
 */
class ScopeClassTrust implements ClassTrustInterface
{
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
     * @return string|null Every reason known, or null when the class is trusted.
     */
    public function distrust(ClassModelData $class): ?string
    {
        $reasons = iterator_to_array($this->reasons($class), false);

        return $reasons === [] ? null : implode('; ', $reasons);
    }

    /**
     * Lists the declarations whose verification makes objects of a class well-formed.
     *
     * @param ClassModelData $class Class of the objects.
     * @return list<Stmt\ClassMethod> The constructor, declared or implicit, and every other method that may write properties.
     */
    public function establishing(ClassModelData $class): array
    {
        $constructor = $this->scope->constructor($class);

        return [...$constructor === null ? [] : [$constructor], ...$this->writers($class, $constructor)];
    }

    /**
     * Lists the methods besides the constructor that may write properties.
     *
     * @param ClassModelData $class Class.
     * @param Stmt\ClassMethod|null $constructor Its constructor.
     * @return list<Stmt\ClassMethod> Methods in source order.
     */
    private function writers(ClassModelData $class, ?Stmt\ClassMethod $constructor): array
    {
        return array_values(array_filter($class->methods, fn (Stmt\ClassMethod $method): bool => $method !== $constructor && $this->writes->writes($method)));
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
        $constructor = $this->scope->constructor($class);
        $declared = $class->method('__construct') !== null;
        $others = false;
        if ($this->scope->foreignWrites() !== []) {
            $others = true;
            yield 'code of the analysed source may change its properties, or create objects without its constructor, through array_walk(), mb_convert_variables(), an ArrayObject, reflection, unserialization, a database fetch, eval, a closure bound to it or a callable the source does not name, at ' . implode(', ', $this->scope->foreignWrites());
        }
        foreach ($class->properties as $property) {
            if ($property->readonly && $property->setVisibility === VisibilityEnum::Public && ($class->invariants !== [] || $property->refinements !== [])) {
                $others = true;
                yield "any code may clone an object with another value of its public(set) property \${$property->name}";
            }
        }
        foreach ($this->writers($class, $constructor) as $method) {
            if ($this->unverified($method)) {
                $others = true;
                yield "method {$method->name->toString()} may write properties and is not verified";
            }
        }
        $result = $constructor === null ? null : $this->scope->result($constructor);
        $reason = match (true) {
            !$declared && !$this->isDefaulted($class) => 'it has no constructor initializing every property',
            !$declared && !$this->isRestricted($class) => null,
            $constructor === null || !$this->contracts->hasContract($constructor) => 'its constructor has no contract',
            $result === null => $others ? null : ($declared ? 'its constructor is recursive or not yet verified' : 'it has no constructor and its property defaults are not yet verified'),
            !$declared && $result->status !== VerificationStatus::Verified => 'it has no constructor and its property defaults are not verified: ' . rtrim($result->message, '.'),
            $result->status !== VerificationStatus::Verified => "its constructor is {$result->status->value}",
            default => null,
        };
        if ($reason !== null) {
            yield $reason;
        }
    }

    /**
     * Tells whether the defaults of a class initialize every property.
     *
     * @param ClassModelData $class Class without a constructor.
     * @return bool False when some property has no default.
     */
    private function isDefaulted(ClassModelData $class): bool
    {
        return array_filter($class->properties, static fn (PropertyModelData $property): bool => $property->default === null) === [];
    }

    /**
     * Tells whether well-formed objects of a class satisfy more than the property types PHP enforces.
     *
     * @param ClassModelData $class Class.
     * @return bool True when it declares an invariant or refines a property.
     */
    private function isRestricted(ClassModelData $class): bool
    {
        return $class->invariants !== [] || array_filter($class->properties, static fn (PropertyModelData $property): bool => $property->refinements !== []) !== [];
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
