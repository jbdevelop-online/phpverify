<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use PHPVerify\Contract\Data\ClassOutlineData;
use PHPVerify\Project\Data\ClassHeaderData;
use PHPVerify\Project\Data\ClassMembersData;
use PHPVerify\Project\Data\OpenNamesData;

/**
 * Finds which classes of a project may extend others, and what they declare.
 *
 * A class can only be extended by code that names a parent. That name means the class declared under it, or one to which a
 * call of class_alias() visibly gives it. If the project shows neither, it may be another name of any class, whichever way
 * PHP is made to call class_alias(), so that no code needs to be recognised as such a call. The methods it must inherit, or
 * PHP does not load it, limit which classes these can be. Likewise a trait that nothing declares may be another name of any
 * trait of the project.
 */
final class SubclassIndex
{
    /** @var array{array<string, true>|null, array<string, true>|null, bool}|null What all traits have together; null until it is needed. */
    private ?array $anyTrait = null;

    /**
     * @param DeclaredClasses $classes Classes of the project.
     */
    public function __construct(private readonly DeclaredClasses $classes) {}

    /**
     * Lists the classes that may extend those of a source.
     *
     * @param OpenNamesData $open Classes of the source that may be extended.
     * @param array<string, true> $analysed Names of the added files whose classes the analysis knows, as keys.
     * @return array<string, list<ClassOutlineData>> Classes by the one they may extend, directly or not; under an empty name those that may extend any.
     */
    public function subclasses(OpenNamesData $open, array $analysed): array
    {
        if ($open->classes === []) {
            return [];
        }
        $subclasses = [];
        foreach ($open->classNames() as $class) {
            $unknown = array_filter($this->classes->childrenOf($class), static fn (array $child): bool => !isset($analysed[$child[1]]));
            $renamed = array_map($this->classes->childrenOf(...), $this->classes->otherNames($class));
            $subclasses[$class] = $this->below(array_merge($unknown, ...$renamed), static fn (string $file): string => $file . (isset($analysed[$file]) ? ' may extend it through a class or name that is not analysed' : ', which is not analysed, may extend it'));
        }
        $unread = array_map(static fn (int|string $file, string $reason): ClassOutlineData => new ClassOutlineData(null, "{$file}, which {$reason}, may extend it", file: (string) $file), array_keys($this->classes->unread()), $this->classes->unread());
        $subclasses[''] = array_merge($unread, ...array_map(
            fn (string $parent): array => $this->classes->isKnown($parent)
                ? []
                : $this->below($this->classes->childrenOf($parent), static fn (string $file): string => "{$file} may extend it as {$parent}, which nothing in the project declares"),
            $this->classes->parents(),
        ));

        return $subclasses;
    }

    /**
     * Describes classes and all that extend them.
     *
     * @param list<array{ClassHeaderData, string}> $classes Classes and their files.
     * @param \Closure(string): string $reason Explains by the file of a class why it may be a subclass.
     * @return list<ClassOutlineData> Classes, each once.
     */
    private function below(array $classes, \Closure $reason): array
    {
        $outlines = $seen = [];
        while ($classes !== []) {
            [$header, $file, $overriding] = array_shift($classes) + [2 => null];
            $key = serialize([$header, $file, $overriding]);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $names = $header->name === null ? [] : [$header->name, ...$this->classes->otherNames($header->name)];
            foreach ($this->outline($header, $file, $reason($file), $overriding) as $outline) {
                $outlines[] = $outline;
                foreach ($names as $name) {
                    array_push($classes, ...array_map(static fn (array $child): array => [...$child, $outline->overriding], $this->classes->childrenOf($name)));
                }
            }
        }

        return $outlines;
    }

    /**
     * Describes what the declarations of a class show.
     *
     * @param ClassHeaderData $header Head of the class.
     * @param string $file File declaring it.
     * @param string $reason Why it may be a subclass.
     * @param array<string, true>|null $overriding Methods that the class at the start of its parents must inherit, as keys; null when it is that class.
     * @return non-empty-list<ClassOutlineData> One for each declaration with this head; one that tells nothing where the file cannot be parsed.
     */
    private function outline(ClassHeaderData $header, string $file, string $reason, ?array $overriding): array
    {
        $outlines = [];
        foreach ($this->classes->declarations($header, $file) as $class) {
            $outlines[] = new ClassOutlineData($header->name, $reason, ...[...$this->withTraits($class), $file, $overriding ?? $class->overriding, $class->hasUnlisted]);
        }

        return $outlines === [] ? [new ClassOutlineData($header->name, $reason, file: $file, overriding: $overriding ?? [])] : $outlines;
    }

    /**
     * Adds the members a class has from traits.
     *
     * @param ClassMembersData $class Class or trait.
     * @param array<string, true> $using Traits that led to this one, as keys.
     * @return array{array<string, true>|null, array<string, true>|null, bool} Methods and properties, null when they may be any, and whether it may reach private ones.
     */
    private function withTraits(ClassMembersData $class, array $using = []): array
    {
        $members = [$class->methods, $class->properties, $class->reachesPrivate];
        foreach (array_diff($class->traits, array_map(strval(...), array_keys($using))) as $name) {
            $traits = $this->classes->traits($name);
            $members = self::together($members, ...match ($traits) {
                null => [[null, null, true]],
                [] => [$this->ofAnyTrait()],
                default => array_map(fn (ClassMembersData $trait): array => $this->withTraits($trait, $using + [$name => true]), $traits),
            });
        }

        return $members;
    }

    /**
     * Lists what a trait that nothing declares may have, since it can only be another name of one that is declared.
     *
     * @return array{array<string, true>|null, array<string, true>|null, bool} Members of all traits.
     */
    private function ofAnyTrait(): array
    {
        $traits = $this->anyTrait === null ? $this->classes->allTraits() : [];

        return $this->anyTrait ??= $traits === null
            ? [null, null, true]
            : self::together([[], [], false], ...array_map(static fn (ClassMembersData $trait): array => [$trait->methods, $trait->properties, $trait->reachesPrivate], $traits));
    }

    /**
     * Combines members.
     *
     * @param array{array<string, true>|null, array<string, true>|null, bool} $members Members, as withTraits() lists them.
     * @param array{array<string, true>|null, array<string, true>|null, bool} ...$others More of them.
     * @return array{array<string, true>|null, array<string, true>|null, bool} All.
     */
    private static function together(array $members, array ...$others): array
    {
        foreach ($others as [$methods, $properties, $reachesPrivate]) {
            $members = [
                $members[0] === null || $methods === null ? null : $members[0] + $methods,
                $members[1] === null || $properties === null ? null : $members[1] + $properties,
                $members[2] || $reachesPrivate,
            ];
        }

        return $members;
    }
}
