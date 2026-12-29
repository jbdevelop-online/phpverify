<?php

declare(strict_types=1);

namespace PHPVerify\Contract\Data;

/**
 * What is known about the code outside the analysed source: the functions it declares and the classes it extends.
 *
 * An unqualified call in a namespace invokes the global function only if no code declares the one of the namespace, so
 * every function not listed is undeclared for certain, undeclared by an accepted assumption, or possibly declared.
 * Likewise a class not listed has no subclass outside the source only where nothing is missing; no assumption replaces that.
 */
final readonly class ProjectEvidenceData
{
    /**
     * @param array<string, string> $declared Functions that may be declared: the place by lower-case fully qualified name.
     * @param string|null $gap Why other functions may be declared and other classes extended too, as a clause; null when it is established that they are not.
     * @param bool $accepted Whether the functions not listed are assumed undeclared in spite of the gap.
     * @param array<string, string> $extended Classes that code outside the source may extend: the place by lower-case fully qualified name.
     */
    public function __construct(public array $declared = [], public ?string $gap = null, public bool $accepted = false, public array $extended = []) {}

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
        return new self($this->declared, $gap, extended: $this->extended);
    }

    /**
     * Returns the evidence completed by a file whose declarations are not analysed.
     *
     * @param string $place Name of the file.
     * @param list<string> $functions Functions it may declare, by lower-case fully qualified name.
     * @param list<string> $classes Classes it may extend, by lower-case fully qualified name.
     * @return self Evidence naming the file for those not listed yet.
     */
    public function with(string $place, array $functions, array $classes): self
    {
        return new self($this->declared + array_fill_keys($functions, $place), $this->gap, $this->accepted, $this->extended + array_fill_keys($classes, $place));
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
     * Explains why code outside the source may extend a class.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return string|null Reason as a clause, or null when it is established that none does.
     */
    public function extending(string $class): ?string
    {
        return match (true) {
            isset($this->extended[$class]) => "{$this->extended[$class]}, which is not analysed, may extend it",
            $this->gap !== null => "it is not established that no other code extends it: {$this->gap}",
            default => null,
        };
    }
}
