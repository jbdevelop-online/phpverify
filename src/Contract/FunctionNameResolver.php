<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Contract\Data\FunctionEvidenceData;

/**
 * Decides which function an unqualified name in a namespace denotes.
 *
 * PHP calls the function of the namespace if it is declared, and the global one otherwise. A function that the calling
 * file declares is the one of the namespace. One that only another file declares is uncertain, since that file need not
 * be loaded. If no analysed file declares it, not even conditionally, the evidence about all other code decides: the
 * global function is called where the one of the namespace is undeclared, and the name records that function where this
 * is only assumed. Otherwise the name is uncertain and records why.
 */
final readonly class FunctionNameResolver
{
    /** Attribute in which php-parser's name resolver leaves the namespaced form of a name it cannot resolve. */
    private const string NAMESPACED = 'namespacedName';

    /** Attribute of a resolved name holding the namespaced function assumed not to be declared. */
    private const string UNDECLARED = 'assumedUndeclared';

    /** Attribute of an uncertain name holding the reason. */
    private const string UNCERTAIN = 'uncertainFunction';

    /**
     * @param array<string, true> $own Lower-case names of the functions the calling file declares anywhere.
     * @param array<string, true> $declared Lower-case names of the functions any analysed file declares anywhere.
     * @param FunctionEvidenceData $outside What is known about the functions other code declares.
     */
    public function __construct(private array $own, private array $declared, private FunctionEvidenceData $outside) {}

    /**
     * Resolves the unqualified function calls among nodes in place.
     *
     * @param list<Node> $nodes Nodes whose other names are resolved.
     */
    public function resolve(array $nodes): void
    {
        foreach ((new NodeFinder())->findInstanceOf($nodes, FuncCall::class) as $call) {
            $namespaced = $call->name instanceof Name ? $call->name->getAttribute(self::NAMESPACED) : null;
            $key = $namespaced instanceof Name ? $namespaced->toLowerString() : null;
            if (!$call->name instanceof Name || $key === null || isset($this->own[$key])) {
                continue;
            }
            $uncertainty = $this->uncertainty($key, $namespaced->toString());
            if ($uncertainty !== null) {
                $call->name->setAttribute(self::NAMESPACED, null);
                $call->name->setAttribute(self::UNCERTAIN, $uncertainty);
            } else {
                $call->name = new Name\FullyQualified($call->name->toString(), ($this->outside->isAssumed() ? [self::UNDECLARED => $namespaced->toString()] : []) + array_diff_key($call->name->getAttributes(), [self::NAMESPACED => true]));
            }
        }
    }

    /**
     * Explains why the function of the namespace may be the one called.
     *
     * @param string $key Its lower-case fully qualified name.
     * @param string $name Its name as called.
     * @return string|null Sentences, or null when it is undeclared or assumed to be.
     */
    private function uncertainty(string $key, string $name): ?string
    {
        return match (true) {
            isset($this->declared[$key]) => "Another analysed file declares {$name}(), but need not be loaded. Import it with use function or write its fully qualified name.",
            isset($this->outside->declared[$key]) => "{$this->outside->declared[$key]} may declare {$name}(), which PHP would then call.",
            $this->outside->gap !== null && !$this->outside->accepted => "It is not established that no code declares {$name}(): {$this->outside->gap}.",
            default => null,
        };
    }

    /**
     * Explains why the function a call invokes is uncertain.
     *
     * @param FuncCall $call Call after {@see resolve()}.
     * @return string Sentences preceded by a space, or an empty string when the name is certain or was not resolved.
     */
    public static function explain(FuncCall $call): string
    {
        $uncertainty = $call->name->getAttribute(self::UNCERTAIN);

        return is_string($uncertainty) ? " {$uncertainty}" : '';
    }

    /**
     * Lists the functions whose absence the resolved calls among nodes rest on.
     *
     * @param list<Node> $nodes Nodes after {@see resolve()}.
     * @return list<string> Distinct fully qualified names in alphabetical order, spelled as first called.
     */
    public static function assumedUndeclaredIn(array $nodes): array
    {
        $names = array_map(static fn (FuncCall $call): mixed => $call->name->getAttribute(self::UNDECLARED), (new NodeFinder())->findInstanceOf($nodes, FuncCall::class));

        return self::distinct(array_values(array_filter($names, is_string(...))));
    }

    /**
     * Orders function names and drops repeated ones, whatever their case.
     *
     * @param list<string> $functions Fully qualified names.
     * @return list<string> Distinct names in alphabetical order, spelled as first listed.
     */
    public static function distinct(array $functions): array
    {
        $names = [];
        foreach ($functions as $name) {
            $names[strtolower($name)] ??= $name;
        }
        ksort($names);

        return array_values($names);
    }

    /**
     * Lists the functions declared among nodes, conditional and nested ones included.
     *
     * @param list<Node> $nodes Name-resolved nodes of a file.
     * @return array<string, true> Lower-case fully qualified names as keys.
     */
    public static function declaredIn(array $nodes): array
    {
        $names = array_map(static fn (Stmt\Function_ $function): string => $function->namespacedName?->toLowerString() ?? '', (new NodeFinder())->findInstanceOf($nodes, Stmt\Function_::class));

        return array_fill_keys($names, true);
    }
}
