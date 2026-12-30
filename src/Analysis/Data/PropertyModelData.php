<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Enum\VisibilityEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\TypeInterface;

/**
 * A declared, typed instance property and the heap slot holding its values.
 */
final readonly class PropertyModelData
{
    /**
     * Whether code outside the class can write or unset the property, so that no fact about it survives outside the class.
     */
    public bool $externallyMutable;

    /**
     * @param string $name Property name without the dollar sign.
     * @param string $owner Lower-case fully qualified name of the declaring class, the topmost one if subclasses declare it again.
     * @param int $ownerId Class tag of the declaring class.
     * @param TypeInterface $type Declared type, which PHP enforces on every write.
     * @param list<\Closure(string): string> $refinements PHPDoc refinements, such as `list<int>`, which PHP does not enforce.
     * @param VisibilityEnum $visibility Visibility for reads.
     * @param VisibilityEnum $setVisibility Visibility for writes, including the initialization of a readonly property.
     * @param bool $readonly Whether the property is readonly.
     * @param Expr|null $default Default value, initializing the property at allocation; null declares none.
     * @param bool $promoted Whether a constructor parameter declares the property.
     */
    public function __construct(
        public string $name,
        public string $owner,
        public int $ownerId,
        public TypeInterface $type,
        public array $refinements,
        public VisibilityEnum $visibility,
        public VisibilityEnum $setVisibility,
        public bool $readonly,
        public ?Expr $default,
        public bool $promoted,
    ) {
        $this->externallyMutable = $setVisibility === VisibilityEnum::Public && !$readonly;
    }

    /**
     * Returns the model of this declaration of a property that a parent class declares too, which PHP stores once.
     *
     * @param self $inherited Model in the parent class.
     * @return self Property in the parent's slot, satisfying the refinements of both.
     */
    public function redeclaring(self $inherited): self
    {
        return new self($this->name, $inherited->owner, $inherited->ownerId, $this->type, [...$inherited->refinements, ...$this->refinements], $this->visibility, $this->setVisibility, $this->readonly, $this->default, $this->promoted);
    }

    /**
     * Returns the identity of the heap slot holding the property's values.
     *
     * @return string Declaring class and property name.
     */
    public function slot(): string
    {
        return $this->owner . '::' . $this->name;
    }

    /**
     * Builds the condition the PHPDoc refinements impose on a value.
     *
     * @param string $term SMT term of the value.
     * @return string Boolean SMT term; true without refinements.
     */
    public function refinement(string $term): string
    {
        return SmtBuilder::and(...array_map(static fn (\Closure $refinement): string => $refinement($term), $this->refinements));
    }
}
