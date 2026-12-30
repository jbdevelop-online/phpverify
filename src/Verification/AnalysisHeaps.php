<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PHPVerify\Analysis\Data\ClassModelData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\FrameData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Heap\ClassTrustInterface;
use PHPVerify\Analysis\Heap\HeapScope;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\TypeInterface;

/**
 * The object state of one analysis, whether program and contract compilation share their heap services, as by default, or not.
 */
final readonly class AnalysisHeaps
{
    /** @var list<HeapScope> */
    private array $scopes;

    /**
     * @param HeapScope $program Heap services of the program compiler.
     * @param HeapScope $contract Heap services of the contract compiler.
     */
    public function __construct(private HeapScope $program, HeapScope $contract)
    {
        $this->scopes = $program === $contract ? [$program] : [$program, $contract];
    }

    /**
     * Starts a new analysis and returns the heap at entry.
     *
     * @param string|null $base Prefix of heap symbols; null where no object state is modelled.
     * @param string|null $class Lower-case name of the class whose code is analysed, or null.
     * @param ClassTrustInterface|null $trust Decides which classes' objects are assumed well-formed; null assumes none.
     * @param list<ClassModelData> $classes Classes the analysis may use.
     * @return HeapData|null Entry heap, or null where no object state is modelled.
     */
    public function begin(?string $base, ?string $class, ?ClassTrustInterface $trust, array $classes): ?HeapData
    {
        foreach ($this->scopes as $heaps) {
            $heaps->begin($base, $class, $trust, $classes);
        }

        return $this->program->entry();
    }

    /**
     * Declares what the analysed code may change.
     *
     * @param FrameData $frame Resolved modification targets.
     */
    public function restrict(FrameData $frame): void
    {
        foreach ($this->scopes as $heaps) {
            $heaps->restrict($frame);
        }
    }

    /**
     * Introduces the object the analysed constructor creates.
     *
     * @param ClassModelData $class Class of the object.
     * @param string $reference SMT term of the object.
     */
    public function construct(ClassModelData $class, string $reference): void
    {
        foreach ($this->scopes as $heaps) {
            $heaps->touch($class);
            $heaps->construct($reference);
        }
    }

    /**
     * Introduces the state of all objects reachable from values of some types, whether or not the analysed code uses it.
     *
     * @param list<TypeInterface> $types Types of parameters or properties.
     */
    public function describe(array $types): void
    {
        $known = [];
        while ($types !== []) {
            $type = ObjectType::of(array_shift($types));
            if ($type !== null && !isset($known[$type->key])) {
                $known[$type->key] = true;
                foreach ($type->instances() as $class) {
                    array_map(static fn (HeapScope $heaps) => $heaps->touch($class), $this->scopes);
                }
                array_unshift($types, ...array_values(array_map(static fn (PropertyModelData $property): TypeInterface => $property->type, $type->slots())));
            }
        }
    }

    /**
     * Builds the condition that every object among some values exists and belongs to its class, well-formed if the
     * class is trusted; they may alias.
     *
     * @param array<string, ExpressionData> $values Symbolic parameters.
     * @param HeapData|null $entry Entry heap, or null where no object state is modelled.
     * @return string Boolean SMT term.
     * @throws UnsupportedException When an object has no heap to live in.
     */
    public function domain(array $values, ?HeapData $entry): string
    {
        $objects = self::objects($values);
        if ($objects !== [] && $entry === null) {
            throw new UnsupportedException('Unsupported object parameter: object state is not available.');
        }

        return SmtBuilder::and(...array_map(fn (ExpressionData $object): string => $this->program->objectFacts($object, $entry ?? throw new \LogicException('No heap.')), $objects));
    }

    /**
     * Tells whether the analysis read object state while it had objects among its parameters, whose entry values may
     * include states no execution reaches.
     *
     * @param array<string, ExpressionData> $values Symbolic parameters.
     * @return bool True when some parameter is an object and object state was read.
     */
    public function observes(array $values): bool
    {
        return self::objects($values) !== [] && array_filter($this->scopes, static fn (HeapScope $heaps): bool => $heaps->observed()) !== [];
    }

    /**
     * Collects the solver constants object state introduced.
     *
     * @return array<string, string> Constant name mapped to its SMT sort.
     */
    public function symbols(): array
    {
        return array_merge(...array_map(static fn (HeapScope $heaps): array => $heaps->symbols(), $this->scopes));
    }

    /**
     * Builds the facts that hold of the entry heap for the classes used.
     *
     * @return string Boolean SMT term.
     */
    public function facts(): string
    {
        return SmtBuilder::and(...array_map(static fn (HeapScope $heaps): string => $heaps->facts(), $this->scopes));
    }

    /**
     * Lists the classes whose objects the analysis assumed well-formed.
     *
     * @return list<string> Lower-case class names.
     */
    public function relied(): array
    {
        return array_merge(...array_map(static fn (HeapScope $heaps): array => $heaps->relied(), $this->scopes));
    }

    /**
     * Lists the classes whose objects the analysis could not assume well-formed.
     *
     * @return list<string> Lower-case class names.
     */
    public function distrusted(): array
    {
        return array_values(array_unique(array_merge(...array_map(static fn (HeapScope $heaps): array => $heaps->distrusted(), $this->scopes))));
    }

    /**
     * Selects the objects among some values.
     *
     * @param array<string, ExpressionData> $values Symbolic values.
     * @return list<ExpressionData> Values of object types.
     */
    private static function objects(array $values): array
    {
        return array_values(array_filter($values, static fn (ExpressionData $value): bool => ObjectType::of($value->sort) !== null));
    }
}
