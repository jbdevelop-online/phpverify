<?php

declare(strict_types=1);

namespace PHPVerify\Contract\Data;

/**
 * What is known about the functions that code outside the analysed source declares.
 *
 * An unqualified call in a namespace invokes the global function only if no code declares the one of the namespace, so
 * every function not listed is undeclared for certain, undeclared by an accepted assumption, or possibly declared.
 */
final readonly class FunctionEvidenceData
{
    /**
     * @param array<string, string> $declared Functions that may be declared: the place by lower-case fully qualified name.
     * @param string|null $gap Why other functions may be declared too, as a clause; null when it is established that they are not.
     * @param bool $accepted Whether the functions not listed are assumed undeclared in spite of the gap.
     */
    public function __construct(public array $declared = [], public ?string $gap = null, public bool $accepted = false) {}

    /**
     * Returns the evidence for a source about whose surroundings nothing is known.
     *
     * @return self Evidence that leaves every function possibly declared.
     */
    public static function none(): self
    {
        return new self(gap: 'code outside the analysed source was not searched');
    }

    /**
     * Returns the evidence left when part of the source to analyse is missing, for which no assumption is accepted.
     *
     * @param string $gap What is missing, as a clause.
     * @return self Evidence with this gap.
     */
    public function lacking(string $gap): self
    {
        return new self($this->declared, $gap);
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
}
