<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Escape\Data\MemberData;
use PHPVerify\Analysis\Heap\InvocationReader;

/**
 * Tells whether code puts together a text that may be one of some names.
 *
 * Literal strings, and literals joined to one, are no such text: the source has them as strings. A value that a
 * parameter, a property or code outside the source gives was made elsewhere, where it is judged. An array counts as each
 * of its elements.
 */
final readonly class ComputedName
{
    /** Variables PHP fills with data it receives. */
    private const array RECEIVED = ['_GET', '_POST', '_REQUEST', '_COOKIE', '_SERVER', '_ENV'];

    /** Functions of PHP returning texts in an array or data they read from one. */
    private const array SPLITTING = ['explode', 'str_split', 'mb_str_split', 'preg_split', 'str_getcsv', 'sscanf', 'file', 'json_decode', 'array_map'];

    /** @var array<string, list<Expr>> Values the code assigns to variables, by name. */
    private array $assigned;

    /**
     * @param list<Node> $nodes Code whose variables the texts may use.
     * @param SourceCode $source Source declaring functions that may make texts.
     */
    public function __construct(array $nodes, private SourceCode $source)
    {
        $assigned = [];
        foreach ((new NodeFinder())->findInstanceOf($nodes, Node::class) as $node) {
            if ($node instanceof Node\Stmt\Foreach_) {
                foreach (CalledValues::names($node->valueVar) as $name) {
                    $assigned[$name][] = $node->expr;
                }
            }
            if (!$node instanceof Expr\Assign && !$node instanceof Expr\AssignRef && !$node instanceof Expr\AssignOp) {
                continue;
            }
            foreach (CalledValues::names($node->var) as $name) {
                $assigned[$name][] = $node instanceof Expr\AssignOp\Concat ? $node : $node->expr;
            }
        }
        $this->assigned = $assigned;
    }

    /**
     * Tells whether an expression makes a text that may be one of some names.
     *
     * @param Expr $value Expression.
     * @param list<string> $names Lower-case names.
     * @param array<string, true> $seen Variables followed already.
     * @return bool True unless its value is made elsewhere or its literal parts are in none of the names.
     */
    public function mayBe(Expr $value, array $names, array $seen = []): bool
    {
        if ($value instanceof Expr\Variable) {
            return is_string($value->name) && !isset($seen[$value->name])
                && (in_array($value->name, self::RECEIVED, true) ? self::matches([null], $names) : array_filter($this->assigned[$value->name] ?? [], fn (Expr $assigned): bool => $this->mayBe($assigned, $names, [...$seen, $value->name => true])) !== []);
        }
        $yielded = match (true) {
            $value instanceof Expr\ArrayDimFetch => [$value->var],
            $value instanceof Expr\FuncCall && !$value->isFirstClassCallable() && self::passes($value) => array_values(array_map(static fn (Node\Arg $argument): Expr => $argument->value, $value->getArgs())),
            $value instanceof Expr\Array_ => array_values(array_map(static fn (Node\ArrayItem $item): Expr => $item->value, $value->items)),
            default => ObjectFlow::yielded($value),
        };
        if ($yielded !== []) {
            return array_filter($yielded, fn (Expr $result): bool => $this->mayBe($result, $names, $seen)) !== [];
        }
        $parts = $this->isReturned($value) ? [null] : self::parts($value);

        return in_array(null, $parts, true) && self::matches($parts, $names);
    }

    /**
     * Tells whether a call runs a function or method of the source that may return a text.
     *
     * @param Expr $value Expression.
     * @return bool True when one of that name declares no result, a string, a callable or any value.
     */
    private function isReturned(Expr $value): bool
    {
        $isFunction = $value instanceof Expr\FuncCall && $value->name instanceof Node\Name;
        $isMethod = ($value instanceof Expr\MethodCall || $value instanceof Expr\NullsafeMethodCall || $value instanceof Expr\StaticCall) && $value->name instanceof Node\Identifier;
        $members = match (true) {
            $isFunction => $this->source->functions()[($value->name->getAttribute('namespacedName') ?? $value->name)->toLowerString()] ?? $this->source->functions()[$value->name->toLowerString()] ?? [],
            $isMethod => $this->source->methods()[$value->name->toLowerString()] ?? [],
            default => [],
        };

        return array_filter($members, static fn (MemberData $member): bool => $member->type === null
            || (new NodeFinder())->findFirst([$member->type], static fn (Node $type): bool => $type instanceof Node\Identifier && in_array($type->toLowerString(), ['string', 'callable', 'mixed'], true)) !== null) !== [];
    }

    /**
     * Tells whether the name of a method called with a computed name may be one of some names.
     *
     * @param Node $name Name in the call.
     * @param list<string> $names Lower-case names.
     * @return bool False for a name written in the code and for a text whose literal parts are in none of the names.
     */
    public static function mayCall(Node $name, array $names): bool
    {
        return $name instanceof Expr && self::matches(self::isText($name) ? self::parts($name) : [null], $names);
    }

    /**
     * Tells whether an expression joins texts.
     *
     * @param Expr $value Expression.
     * @return bool True for a concatenation, a string with values in it and a literal string.
     */
    private static function isText(Expr $value): bool
    {
        return $value instanceof Expr\BinaryOp\Concat || $value instanceof Node\Scalar\InterpolatedString || $value instanceof Node\Scalar\String_;
    }

    /**
     * Divides a text into its parts.
     *
     * @param Expr $value Expression.
     * @return list<string|null> Literal parts, and null for each computed one; none for a value that is made elsewhere.
     */
    private static function parts(Expr $value): array
    {
        return match (true) {
            $value instanceof Node\Scalar\String_ => [$value->value],
            $value instanceof Expr\BinaryOp\Concat => [...self::parts($value->left) ?: [null], ...self::parts($value->right) ?: [null]],
            $value instanceof Node\Scalar\InterpolatedString => array_values(array_map(static fn (Node $part): ?string => $part instanceof Node\InterpolatedStringPart ? $part->value : null, $value->parts)),
            $value instanceof Expr\AssignOp\Concat, $value instanceof Expr\Cast\String_, $value instanceof Expr\FuncCall && !$value->isFirstClassCallable() && self::makesText($value) => [null],
            default => [],
        };
    }

    /**
     * Tells whether a call runs a function of PHP that makes a text.
     *
     * @param Expr\FuncCall $call Call.
     * @return bool True when its declared result is a string or may be one; a function returning any value returns one made elsewhere.
     */
    private static function makesText(Expr\FuncCall $call): bool
    {
        return in_array(InvocationReader::functionName($call), self::SPLITTING, true) || preg_match('/\bstring\b/', self::result($call)) === 1;
    }

    /**
     * Tells whether a call runs a function of PHP that may return one of its arguments or elements of them.
     *
     * @param Expr\FuncCall $call Call.
     * @return bool True when its result is an array or any value, and it makes no text.
     */
    private static function passes(Expr\FuncCall $call): bool
    {
        return !self::makesText($call) && $call->getArgs() !== [] && preg_match('/\b(?:array|mixed)\b/', self::result($call)) === 1;
    }

    /**
     * Returns the type that a function of PHP declares for its result.
     *
     * @param Expr\FuncCall $call Call.
     * @return string Type, or an empty string for a function that is not known or declares none.
     */
    private static function result(Expr\FuncCall $call): string
    {
        $name = InvocationReader::functionName($call);

        return $name !== null && function_exists($name) && (new \ReflectionFunction($name))->isInternal() ? (string) (new \ReflectionFunction($name))->getReturnType() : '';
    }

    /**
     * Compares the literal parts of a text with names.
     *
     * @param list<string|null> $parts Parts; null stands for any text.
     * @param list<string> $names Lower-case names.
     * @return bool True when the text may be one of them, also with a leading backslash.
     */
    private static function matches(array $parts, array $names): bool
    {
        $pattern = '~\A' . implode('', array_map(static fn (?string $part): string => $part === null ? '.*' : preg_quote($part, '~'), $parts)) . '\z~is';

        return array_filter($names, static fn (string $name): bool => preg_match($pattern, $name) === 1 || preg_match($pattern, "\\{$name}") === 1) !== [];
    }
}
