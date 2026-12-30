<?php

declare(strict_types=1);

namespace PHPVerify\Contract\Data;

/**
 * What is known about the code outside the analysed source: the functions it declares and the classes it extends.
 *
 * An unqualified call in a namespace invokes the global function only if no code declares the one of the namespace, so
 * every function not listed is undeclared for certain, undeclared by an accepted assumption, or possibly declared.
 * Likewise only the subclasses listed exist outside the source where nothing is missing; no assumption replaces that.
 */
final readonly class ProjectEvidenceData
{
    /**
     * @param array<string, string> $declared Functions that may be declared: the place by lower-case fully qualified name.
     * @param string|null $gap Why other functions may be declared and other classes extended too, as a clause; null when it is established that they are not.
     * @param bool $accepted Whether the functions not listed are assumed undeclared in spite of the gap.
     * @param array<string, list<ClassOutlineData>>|null $subclasses Classes that may extend one the source names, directly or not, by its lower-case fully qualified name; under an empty name those that may extend any class, since nothing declares their parent. A class that is no key was not searched for. Null when the source is known to be all there is.
     */
    public function __construct(public array $declared = [], public ?string $gap = null, public bool $accepted = false, public ?array $subclasses = null) {}

    /**
     * Returns the evidence for a source about whose surroundings nothing is known.
     *
     * @return self Evidence that leaves every function possibly declared and every class possibly extended.
     */
    public static function none(): self
    {
        return new self(gap: 'code outside the analysed source was not searched');
    }

    /**
     * Returns the evidence left when a part of the source cannot be read, for which no assumption is accepted.
     *
     * @param string $gap What is missing, as a clause.
     * @return self Evidence with this gap.
     */
    public function lacking(string $gap): self
    {
        return new self($this->declared, $gap, subclasses: $this->subclasses);
    }

    /**
     * Returns the evidence completed by a file whose declarations are not analysed.
     *
     * @param string $place Name of the file.
     * @param list<string> $functions Functions it may declare, by lower-case fully qualified name.
     * @return self Evidence naming the file for those not listed yet.
     */
    public function with(string $place, array $functions): self
    {
        return new self($this->declared + array_fill_keys($functions, $place), $this->gap, $this->accepted, $this->subclasses);
    }

    /**
     * Returns the evidence completed by the classes that may extend others.
     *
     * @param array<string, list<ClassOutlineData>> $subclasses Classes by the one they may extend; an empty name stands for any.
     * @return self Evidence.
     */
    public function withSubclasses(array $subclasses): self
    {
        return new self($this->declared, $this->gap, $this->accepted, $subclasses);
    }

    /**
     * Tells whether the functions not listed are only assumed to be undeclared.
     *
     * @return bool True when results must name them.
     */
    public function isAssumed(): bool
    {
        return $this->gap !== null && $this->accepted;
    }

    /**
     * Lists the classes whose declaration is known and that may extend a class.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return list<ClassOutlineData> Classes, among them those that may extend any.
     */
    public function subclassesOf(string $class): array
    {
        return [...$this->subclasses[$class] ?? [], ...$this->subclasses[''] ?? []];
    }

    /**
     * Explains why classes that are not listed may extend a class.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return string|null Reason as a clause, or null when it is established that none does.
     */
    public function unlisted(string $class): ?string
    {
        $gap = $this->gap ?? ($this->subclasses === null || isset($this->subclasses[$class]) ? null : 'no contract depends on it, so the project was not searched for its subclasses');

        return $gap === null ? null : "it is not established that no other code extends it: {$gap}";
    }
}
