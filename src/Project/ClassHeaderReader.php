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
 * Reads the heads of the classes in a source from its tokens, which takes far less time than parsing it and works for files
 * that are not valid PHP too.
 */
final class ClassHeaderReader
{
    private const array NAMES = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];

    /** @var list<PhpToken> */
    private array $tokens = [];

    private int $position = 0;

    /**
     * Lists the classes and traits a source declares anywhere, anonymous classes included.
     *
     * @param string $source PHP source. What follows `__halt_compiler()` is read as a source of its own, since it may be an archive.
     * @return list<ClassHeaderData> Heads in source order.
     */
    public function read(string $source): array
    {
        $this->tokens = array_values(array_filter(PhpToken::tokenize($source), static fn (PhpToken $token): bool => !$token->isIgnorable()));
        $names = new NameContext(new Collecting());
        $names->startNamespace();
        $headers = [];
        $depth = $top = 0;
        for ($this->position = 0; $this->token() !== null; $this->position++) {
            $token = $this->token();
            if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->is('}')) {
                $depth--;
            } elseif ($token->is(T_NAMESPACE)) {
                $names->startNamespace($this->name(1));
                $top = $depth + ($this->token($this->name(1) === null ? 1 : 2)?->is('{') === true ? 1 : 0);
            } elseif ($token->is(T_USE) && $depth === $top) {
                $this->import($names);
            } elseif ($token->is([T_CLASS, T_TRAIT]) && $this->token(-1)?->is([T_DOUBLE_COLON, T_FUNCTION, T_CONST]) !== true) {
                $header = $this->header($names);
                $headers = $header === null ? $headers : [...$headers, $header];
            } elseif ($token->is(T_HALT_COMPILER)) {
                $rest = substr($source, $token->pos + strlen($token->text));

                return str_contains($rest, '<?') ? [...$headers, ...(new self())->read($rest)] : $headers;
            }
        }

        return $headers;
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
                $open += $this->token($next)->is('(') ? 1 : ($this->token($next)->is(')') ? -1 : 0);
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
