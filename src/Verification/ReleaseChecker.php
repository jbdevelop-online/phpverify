<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Data\ClassModelData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Escape\Data\ReleaseEffectsData;
use PHPVerify\Analysis\Escape\DestructorAnalysis;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\SourcePlace;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Type\UnionType;
use PHPVerify\Contract\Data\SignatureData;

/**
 * Tells whether an object of unknown class may change what a function is proved to do when it ceases to exist there.
 */
final readonly class ReleaseChecker
{
    /**
     * @param DestructorAnalysis $destructors What the destructors of the source may do.
     */
    public function __construct(private DestructorAnalysis $destructors) {}

    /**
     * Fails for a function that works with modelled objects and may release an object whose destructor changes them.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function.
     * @param SignatureData $signature Its signature, with the receiver.
     * @param list<ClassModelData> $models Classes whose objects it may handle.
     * @throws UnsupportedException When a parameter, or a property of one, may be any object and some destructor may have such an effect.
     */
    public function assertHarmless(Stmt\Function_|Stmt\ClassMethod $function, SignatureData $signature, array $models): void
    {
        $types = array_map(static fn (ExpressionData $parameter): TypeInterface => $parameter->sort, array_values($signature->parameters));
        $objects = array_filter(array_map(ObjectType::of(...), $types));
        foreach ($objects as $object) {
            array_push($types, ...array_map(static fn (PropertyModelData $property): TypeInterface => $property->type, $object->model()->slots()));
        }
        if ($objects === [] || array_filter($types, UnionType::mayHoldAnyObject(...)) === []) {
            return;
        }
        $properties = [];
        foreach ($models as $model) {
            $properties += array_fill_keys(array_map(static fn (PropertyModelData $property): string => $property->name, $model->slots()), true);
        }
        $catches = (new NodeFinder())->findFirstInstanceOf($function->stmts ?? [], Stmt\Catch_::class) !== null;
        foreach ($this->destructors->effects() as $effects) {
            $harm = $this->harm($effects, $properties, $catches);
            if ($harm !== null) {
                throw new UnsupportedException("Unsupported values of any class beside modelled objects: releasing one may run {$effects->class}::__destruct(), which {$harm}. Declare their types.");
            }
        }
    }

    /**
     * Explains how a destructor may change what a function relies on.
     *
     * @param ReleaseEffectsData $effects What the destructor may do.
     * @param array<string, true> $properties Names of the properties of modelled objects.
     * @param bool $catches Whether the function catches exceptions, which an error in the destructor may cause.
     * @return string|null Clause, or null when it does not.
     */
    private function harm(ReleaseEffectsData $effects, array $properties, bool $catches): ?string
    {
        if ($effects->obstacle !== null) {
            return $effects->obstacle;
        }
        foreach ($effects->written as $name => $place) {
            if ($name === '' || isset($properties[$name])) {
                return 'may change ' . ($name === '' ? 'a property of one' : "a property \${$name}") . ' at ' . SourcePlace::of($place);
            }
        }

        return $catches && !$effects->isEmpty ? 'may fail with an error that the function catches' : null;
    }
}
