<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use PhpParser\ErrorHandler\Collecting;
use PhpParser\NameContext;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Use_;
use PhpToken;
use PHPVerify\Project\Data\ClassHeaderData;

/**
 * Reads the heads of the classes in the tokens of one source.
 */
final class ClassHeaderScanner
{
    private const array NAMES = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];

    /** Identifiers of `{` and `}`. */
    private const int OPENING = 123;

    private const int CLOSING = 125;

    /** Identifiers of `(` and `)`, which text in a string or outside code does not have. */
    private const int PARENTHESIS = 40;

    private const int PARENTHESIS_END = 41;

    /** @var list<PhpToken> */
    private array $tokens = [];

    private int $position = 0;

    /** @var list<ClassHeaderData> */
    private array $headers = [];

    private readonly NameContext $names;

    private int $depth = 0;

    private int $top = 0;

    private function __construct()
    {
        $this->names = new NameContext(new Collecting());
        $this->names->startNamespace();
    }

    /**
     * Lists the classes and traits a source declares anywhere, anonymous classes included.
     *
     * @param iterable<list<PhpToken>> $parts Tokens of the source, in parts that end after a statement or block.
     * @return list<ClassHeaderData> Heads in source order.
     */
    public static function read(iterable $parts): array
    {
        $scanner = new self();
        foreach ($parts as $tokens) {
            $scanner->scan($tokens);
        }

        return $scanner->headers;
    }

    /**
     * Reads the next tokens.
     *
     * @param list<PhpToken> $tokens Tokens.
     */
    private function scan(array $tokens): void
    {
        $this->tokens = [];
        foreach ($tokens as $token) {
            if (!$token->isIgnorable()) {
                $this->tokens[] = $token;
            }
        }
        for ($this->position = 0; $this->position < count($this->tokens); $this->position++) {
            $token = $this->tokens[$this->position];
            switch ($token->id) {
                case self::OPENING:
                case T_CURLY_OPEN:
                case T_DOLLAR_OPEN_CURLY_BRACES:
                    $this->depth++;
                    break;
                case self::CLOSING:
                    $this->depth--;
                    break;
                case T_NAMESPACE:
                    $this->names->startNamespace($this->name(1));
                    $this->top = $this->depth + ($this->token($this->name(1) === null ? 1 : 2)?->is('{') === true ? 1 : 0);
                    break;
                case T_USE:
                    if ($this->depth === $this->top) {
                        $this->import($this->names);
                    }
                    break;
                case T_CLASS:
                case T_TRAIT:
                    $header = $this->token(-1)?->is([T_DOUBLE_COLON, T_FUNCTION, T_CONST]) === true ? null : $this->header($this->names);
                    if ($header !== null) {
                        $this->headers[] = $header;
                    }
                    break;
            }
        }
    }

    /**
     * Reads the head at the current token.
     *
     * @param NameContext $names Namespace and imports.
     * @return ClassHeaderData|null Head, or null where the word begins no class.
     */
    private function header(NameContext $names): ?ClassHeaderData
    {
        $name = $this->token(1)?->is(T_STRING) === true ? $this->token(1)->text : null;
        $next = $name === null ? 1 : 2;
        if ($name === null && $this->token(1)?->is('(') === true) {
            for ($open = 0; $this->token($next) !== null; $next++) {
                $open += match ($this->token($next)->id) {
                    self::PARENTHESIS => 1,
                    self::PARENTHESIS_END => -1,
                    default => 0,
                };
                if ($open === 0) {
                    $next++;
                    break;
                }
            }
        }
        $parent = $this->token($next)?->is(T_EXTENDS) === true ? $this->name($next + 1) : null;
        if ($name === null && $parent === null) {
            return null;
        }

        return new ClassHeaderData(
            $name === null ? null : Name::concat($names->getNamespace(), $name)?->toLowerString(),
            $parent === null ? null : $names->getResolvedClassName($parent)->toLowerString(),
            $this->token()?->is(T_TRAIT) === true,
        );
    }

    /**
     * Reads the import at the current token and moves to its end.
     *
     * @param NameContext $names Receives the imported class names.
     */
    private function import(NameContext $names): void
    {
        $prefix = null;
        $isClass = $namesClasses = $this->token(1)?->is([T_FUNCTION, T_CONST]) !== true;
        for ($this->position++; $this->token() !== null && !$this->token()->is([';', '(']); $this->position++) {
            if ($this->token()->is([T_FUNCTION, T_CONST])) {
                $isClass = false;
                continue;
            }
            $name = $this->name(0);
            if ($name === null) {
                $isClass = $this->token()->is(',') ? $namesClasses : $isClass;
                continue;
            }
            if ($this->token(1)?->is(T_NS_SEPARATOR) === true) {
                $prefix = $name;
                continue;
            }
            $alias = $this->token(1)?->is(T_AS) === true ? $this->token(2)?->text : null;
            $this->position += $alias === null ? 0 : 2;
            if ($isClass) {
                $names->addAlias(Name::concat($prefix, $name) ?? $name, $alias ?? $name->getLast(), Use_::TYPE_NORMAL);
            }
        }
    }

    /**
     * Returns a token.
     *
     * @param int $offset Distance from the current one, without whitespace and comments.
     * @return PhpToken|null Token, or null outside the source.
     */
    private function token(int $offset = 0): ?PhpToken
    {
        return $this->tokens[$this->position + $offset] ?? null;
    }

    /**
     * Returns the name a token is.
     *
     * @param int $offset Distance from the current token.
     * @return Name|null Name, qualified as it is written, or null for other tokens.
     */
    private function name(int $offset): ?Name
    {
        $token = $this->token($offset);

        return match (true) {
            $token === null || !$token->is(self::NAMES) => null,
            $token->is(T_NAME_FULLY_QUALIFIED) => new Name\FullyQualified(substr($token->text, 1)),
            $token->is(T_NAME_RELATIVE) => new Name\Relative(substr($token->text, strlen('namespace\\'))),
            default => new Name($token->text),
        };
    }
}
