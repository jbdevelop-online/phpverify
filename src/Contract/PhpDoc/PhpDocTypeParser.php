<?php

declare(strict_types=1);

namespace PHPVerify\Contract\PhpDoc;

use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\EnumModelsInterface;
use PHPVerify\Analysis\Type\FloatType;
use PHPVerify\Analysis\Type\IntStringType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\NullType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Type\UnionType;
use PHPVerify\Contract\Data\DeclaredTypeData;

/**
 * Parses a restricted PHPDoc type language into declared types; override scalars() or generic() to extend it.
 *
 * Supported are int, bool, float, string, mixed, unions such as `int|string` and its synonym array-key, `?T`, `T[]`,
 * shapes such as `array{id: int, name?: string}`, `list<T>`, `non-empty-list<T>`, `array<T>`, `array<K, T>` and `non-empty-array<K, T>` with K one of int, string, array-key or
 * int|string, and enums of the source written with their fully qualified name, as in `list<\App\Suit>`. `int|string` declares any int or string, "5" included, not a stored key. Refinements of element types,
 * as in `list<list<int>>`, are not assumed; refinements of the outer type are.
 */
class PhpDocTypeParser
{
    private ?EnumModelsInterface $enums = null;

    /**
     * Returns a copy that supports fully qualified names of the given enums.
     *
     * @param EnumModelsInterface $enums Enums of the analysed source.
     * @return static Parser resolving enum names.
     */
    public function withEnums(EnumModelsInterface $enums): static
    {
        $copy = clone $this;
        $copy->enums = $enums;

        return $copy;
    }

    /**
     * Parses a type if it is in the supported language.
     *
     * @param string $type PHPDoc type.
     * @return DeclaredTypeData|null Declared type with its refinements, or null.
     */
    public function find(string $type): ?DeclaredTypeData
    {
        try {
            return $this->parse($type);
        } catch (UnsupportedException) {
            return null;
        }
    }

    /**
     * Parses a type.
     *
     * @param string $type PHPDoc type.
     * @return DeclaredTypeData Declared type with its refinements.
     * @throws UnsupportedException For any type outside the supported language.
     */
    public function parse(string $type): DeclaredTypeData
    {
        $position = 0;
        $tokens = self::tokens($type);
        $declared = $this->union($tokens, $position, $type);

        return $position === count($tokens) && $declared instanceof DeclaredTypeData ? $declared : throw self::unsupported($type);
    }

    /**
     * Maps scalar type names to types.
     *
     * @return array<string, TypeInterface> Lower-case name mapped to type.
     */
    protected function scalars(): array
    {
        return [
            'int' => SortEnum::Int,
            'bool' => SortEnum::Bool,
            'float' => new FloatType(),
            'string' => new ByteStringType(),
            'mixed' => UnionType::mixed(),
            'array' => new ArrayType(UnionType::mixed()),
        ];
    }

    /**
     * Builds a generic array type from its name and parsed arguments.
     *
     * @param string $name Lower-case generic name.
     * @param list<DeclaredTypeData|string> $arguments Type arguments; the keyword null as a string.
     * @param string $source Whole type, for messages.
     * @return DeclaredTypeData Declared array type.
     * @throws UnsupportedException For an unsupported generic or key type.
     */
    protected function generic(string $name, array $arguments, string $source): DeclaredTypeData
    {
        $value = end($arguments);
        if (!$value instanceof DeclaredTypeData) {
            throw self::unsupported($source);
        }

        $keys = count($arguments) === 2 ? $this->keys($arguments[0], $source) : null;
        $refinements = match (true) {
            $name === 'list' && count($arguments) === 1 => [PhpArraySmt::isList(...)],
            $name === 'non-empty-list' && count($arguments) === 1 => [PhpArraySmt::isList(...), self::nonEmpty(...)],
            $name === 'array' && count($arguments) <= 2 => [],
            $name === 'non-empty-array' && count($arguments) <= 2 => [self::nonEmpty(...)],
            default => throw self::unsupported($source),
        };
        $keyRefinement = $keys === null ? [] : [static fn (string $term): string => PhpArraySmt::keysAre($term, $keys)];

        return new DeclaredTypeData(new ArrayType($value->type), [...$refinements, ...$keyRefinement]);
    }

    /**
     * Interprets a key type argument.
     *
     * @param DeclaredTypeData|string $key Parsed key type, or a keyword.
     * @param string $source Whole type, for messages.
     * @return bool|null True for int keys, false for string keys, null for both.
     * @throws UnsupportedException For other key types.
     */
    private function keys(DeclaredTypeData|string $key, string $source): ?bool
    {
        return match (true) {
            !$key instanceof DeclaredTypeData => throw self::unsupported($source),
            $key->type->equals(new IntStringType()) => null,
            $key->type->equals(SortEnum::Int) => true,
            $key->type->equals(new ByteStringType()) => false,
            default => throw self::unsupported($source),
        };
    }

    /**
     * Parses a union; refinements of its members are not assumed, except those of a single type beside null.
     *
     * @param list<string> $tokens Tokens.
     * @param int $position Current token, advanced past the union.
     * @param string $source Whole type, for messages.
     * @return DeclaredTypeData|string Declared type, or the keyword null.
     * @throws UnsupportedException For other unions.
     */
    private function union(array $tokens, int &$position, string $source): DeclaredTypeData|string
    {
        $members = [$this->atom($tokens, $position, $source)];
        while (($tokens[$position] ?? null) === '|') {
            ++$position;
            $members[] = $this->atom($tokens, $position, $source);
        }

        $others = array_values(array_filter($members, static fn (DeclaredTypeData|string $member): bool => $member !== 'null'));

        return match (true) {
            count($members) === 1 => $members[0],
            count($members) === 2 && count($others) === 1 && $others[0] instanceof DeclaredTypeData => self::nullable($others[0]),
            default => new DeclaredTypeData(UnionType::of(array_map(static fn (DeclaredTypeData|string $member): TypeInterface => $member instanceof DeclaredTypeData ? $member->type : new NullType(), $members))),
        };
    }

    /**
     * Parses a type and the `[]` after it, each of which makes it the type of an array's values.
     *
     * @param list<string> $tokens Tokens.
     * @param int $position Current token, advanced past the type.
     * @param string $source Whole type, for messages.
     * @return DeclaredTypeData|string Declared type, or the keyword null.
     * @throws UnsupportedException For unsupported types.
     */
    private function atom(array $tokens, int &$position, string $source): DeclaredTypeData|string
    {
        $type = $this->single($tokens, $position, $source);
        while (($tokens[$position] ?? null) === '[]') {
            ++$position;
            $type = $this->generic('array', [$type], $source);
        }

        return $type;
    }

    /**
     * Parses a nullable, named or generic type.
     *
     * @param list<string> $tokens Tokens.
     * @param int $position Current token, advanced past the type.
     * @param string $source Whole type, for messages.
     * @return DeclaredTypeData|string Declared type, or the keyword null.
     * @throws UnsupportedException For unsupported names.
     */
    private function single(array $tokens, int &$position, string $source): DeclaredTypeData|string
    {
        $token = strtolower($tokens[$position++] ?? '');
        if ($token === '(') {
            $inner = $this->union($tokens, $position, $source);

            return ($tokens[$position++] ?? null) === ')' ? $inner : throw self::unsupported($source);
        }
        if ($token === '?') {
            $inner = $this->atom($tokens, $position, $source);

            return $inner instanceof DeclaredTypeData ? self::nullable($inner) : throw self::unsupported($source);
        }

        if (($tokens[$position] ?? null) === '<') {
            return $this->generic($token, $this->arguments($tokens, $position, $source), $source);
        }

        if ($token === 'array' && ($tokens[$position] ?? null) === '{') {
            return $this->shape($tokens, $position, $source);
        }

        $enum = str_starts_with($token, '\\') ? $this->enums?->find(substr($token, 1)) : null;

        return match (true) {
            $enum !== null => new DeclaredTypeData($enum),
            $token === 'null' => $token,
            $token === 'array-key' => new DeclaredTypeData(new IntStringType()),
            isset($this->scalars()[$token]) => new DeclaredTypeData($this->scalars()[$token]),
            default => throw self::unsupported($source),
        };
    }

    /**
     * Parses angle-bracketed, comma-separated type arguments.
     *
     * @param list<string> $tokens Tokens.
     * @param int $position Position of `<`, advanced past `>`.
     * @param string $source Whole type, for messages.
     * @return list<DeclaredTypeData|string> Arguments.
     * @throws UnsupportedException When the brackets are malformed.
     */
    private function arguments(array $tokens, int &$position, string $source): array
    {
        $arguments = [];
        do {
            ++$position;
            $arguments[] = $this->union($tokens, $position, $source);
        } while (($tokens[$position] ?? null) === ',');

        return ($tokens[$position++] ?? null) === '>' ? $arguments : throw self::unsupported($source);
    }

    /**
     * Parses the fields of a shape, the type of arrays with exactly these keys.
     *
     * @param list<string> $tokens Tokens.
     * @param int $position Position of `{`, advanced past `}`.
     * @param string $source Whole type, for messages.
     * @return DeclaredTypeData Array type; its refinements require the fields and exclude other keys.
     * @throws UnsupportedException For open and empty shapes and malformed ones.
     */
    private function shape(array $tokens, int &$position, string $source): DeclaredTypeData
    {
        $required = $all = [];
        do {
            ++$position;
            if (($tokens[$position] ?? null) === '}' && $all !== []) {
                break;
            }
            $key = self::shapeKey($tokens, $position);
            $isOptional = $key !== null && $tokens[$position + 1] === '?';
            $position += $key === null ? 0 : ($isOptional ? 3 : 2);
            $key ??= count($all);
            $type = $this->union($tokens, $position, $source);
            if (isset($all[$key])) {
                throw self::unsupported($source);
            }
            $all[$key] = $type instanceof DeclaredTypeData ? $type->type : new NullType();
            $required += $isOptional ? [] : [$key => $all[$key]];
        } while (($tokens[$position] ?? null) === ',');
        if (($tokens[$position++] ?? null) !== '}') {
            throw self::unsupported($source);
        }
        $type = new ArrayType(UnionType::of(array_values($all)));

        return new DeclaredTypeData($type->withFields($all, array_fill_keys(array_keys(array_diff_key($all, $required)), true)), [static fn (string $term): string => $type->hasShape($term, $all, $required)]);
    }

    /**
     * Reads the key of a field.
     *
     * @param list<string> $tokens Tokens.
     * @param int $position Position of the field.
     * @return int|string|null Key, or null when the field has none.
     */
    private static function shapeKey(array $tokens, int $position): int|string|null
    {
        $name = $tokens[$position] ?? '';
        $hasKey = ($tokens[$position + 1] ?? null) === ':' || (($tokens[$position + 1] ?? null) === '?' && ($tokens[$position + 2] ?? null) === ':');

        return $hasKey ? array_key_first([trim($name, '\'"') => true]) : null;
    }

    /**
     * Makes a declared type nullable; its refinements apply where the value is not null.
     *
     * @param DeclaredTypeData $inner Non-null declared type.
     * @return DeclaredTypeData Nullable declared type.
     */
    private static function nullable(DeclaredTypeData $inner): DeclaredTypeData
    {
        $type = new NullableType($inner->type);
        $refinements = array_map(
            static fn (\Closure $refinement): \Closure => static fn (string $term): string => SmtBuilder::implies(
                SmtBuilder::not($type->nullness($term)),
                $refinement(SmtBuilder::nonNull($term)),
            ),
            $inner->refinements,
        );

        return new DeclaredTypeData($type, $refinements);
    }

    /**
     * Builds the condition that an array is not empty.
     *
     * @param string $term SMT array term.
     * @return string Boolean SMT term.
     */
    private static function nonEmpty(string $term): string
    {
        return SmtBuilder::apply('>', PhpArraySmt::count($term), '0');
    }

    /**
     * Splits a type into names and punctuation.
     *
     * @param string $type PHPDoc type.
     * @return list<string> Tokens.
     */
    private static function tokens(string $type): array
    {
        preg_match_all('/\\\\?[A-Za-z_][A-Za-z0-9_\-]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*|\d+|\'[^\'\\\\]*\'|"[^"\\\\]*"|\[\]|\S/', $type, $matches);

        return $matches[0];
    }

    /**
     * Builds the exception for an unsupported type.
     *
     * @param string $type Whole type.
     * @return UnsupportedException Exception.
     */
    private static function unsupported(string $type): UnsupportedException
    {
        return new UnsupportedException("Unsupported PHPDoc type: {$type}.");
    }
}
