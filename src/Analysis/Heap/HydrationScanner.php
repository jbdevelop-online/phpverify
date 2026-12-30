<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Escape\MethodResolver;
use PHPVerify\Analysis\Heap\Data\SourceFactsData;

/**
 * Finds code that may make PHP fill objects of the analysed classes with data, private properties included, without
 * their constructor or before it: unserialization, database rows fetched into a class and the class map of SOAP.
 */
final class HydrationScanner
{
    /** Functions restoring objects of any class from a string. */
    private const array RESTORING = ['unserialize', 'igbinary_unserialize', 'msgpack_unpack', 'msgpack_unserialize', 'session_decode'];

    /** Parameters of functions fetching a row into a class, which is that named `class`. */
    private const array FETCHING_FUNCTIONS = ['mysqli_fetch_object' => ['result', 'class', 'constructor_args'], 'pg_fetch_object' => ['result', 'row', 'class', 'constructor_args']];

    /** Parameters of methods fetching a row into a class, which is that named `class`. */
    private const array FETCHING_METHODS = ['fetchobject' => ['class', 'constructorArgs'], 'fetch_object' => ['class', 'constructor_args']];

    /** Parameters of methods of PDO, of which the last is a mode; the class it needs follows without a name. */
    private const array MODE_METHODS = ['fetchall' => ['mode'], 'setfetchmode' => ['mode'], 'query' => ['query', 'fetchMode']];

    /** Constants of PDO whose modes create objects or return what a callable does. */
    private const array MODES = ['fetch_class', 'fetch_classtype', 'fetch_func'];

    /**
     * Finds such code.
     *
     * @param list<Node> $nodes Name-resolved nodes of a file of the analysed source.
     * @param SourceFactsData $facts What is known about the whole source.
     * @param MethodResolver $calls Tells which calls run methods of the source, which fill objects only if their own code does.
     * @return list<Node> Nodes in source order.
     */
    public function findHydrations(array $nodes, SourceFactsData $facts, MethodResolver $calls): array
    {
        $declared = null;
        $finder = new NodeFinder();
        $found = [];
        $settled = [];
        foreach ($finder->findInstanceOf($nodes, Node::class) as $node) {
            $harmful = $this->hydrates($node, $facts->classes, $facts->providesDatabase);
            if ($harmful !== null && ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\StaticCall)) {
                $declared ??= $calls->declaredCalls($nodes);
                $harmful = isset($declared[spl_object_id($node)]) ? null : $harmful;
            }
            if ($harmful) {
                $found[] = $node;
            }
            if ($harmful !== null) {
                $settled += array_fill_keys(array_map(spl_object_id(...), $finder->find([$node], $this->namesMode(...))), true);
            } elseif ($this->namesMode($node) && !isset($settled[spl_object_id($node)])) {
                $found[] = $node;
            }
        }

        return $found;
    }

    /**
     * Decides about one node.
     *
     * @param Node $node Any node.
     * @param array<string, true>|null $classes Classes of the source by lower-case name, or null when any name may denote one.
     * @param bool $database Whether the source may use a database driver of PHP.
     * @return bool|null Whether it may fill an object; null where the node has nothing to do with it.
     */
    private function hydrates(Node $node, ?array $classes, bool $database): ?bool
    {
        if ($node instanceof Node\Scalar\String_) {
            $name = strtolower(ltrim($node->value, '\\'));

            return in_array($name, self::RESTORING, true) || isset(self::FETCHING_FUNCTIONS[$name]) || isset(self::FETCHING_METHODS[$name]) || $name === 'classmap' ? true : null;
        }
        if (!$node instanceof Expr\FuncCall && !$node instanceof Expr\MethodCall && !$node instanceof Expr\NullsafeMethodCall && !$node instanceof Expr\StaticCall) {
            return null;
        }
        $name = match (true) {
            $node instanceof Expr\FuncCall => InvocationReader::functionName($node) ?? ($node->name instanceof Node\Name ? '' : null),
            default => $node->name instanceof Node\Identifier ? $node->name->toLowerString() : null,
        };
        if ($name === null) {
            return !$node->isFirstClassCallable() && $this->passesClassName($node->getArgs(), $classes) ? true : null;
        }

        return $node instanceof Expr\FuncCall ? $this->functionHydrates($name, $node, $classes) : $this->methodHydrates($name, $node, $classes, $database);
    }

    /**
     * Decides about a call of a named function.
     *
     * @param string $name Lower-case name.
     * @param Expr\FuncCall $call Call.
     * @param array<string, true>|null $classes Classes of the source.
     * @return bool|null Whether it may fill an object; null for other functions.
     */
    private function functionHydrates(string $name, Expr\FuncCall $call, ?array $classes): ?bool
    {
        $parameters = self::FETCHING_FUNCTIONS[$name] ?? null;

        return match (true) {
            in_array($name, self::RESTORING, true) => $call->isFirstClassCallable() || !($name === 'unserialize' && $this->excludesClasses($call->getArgs(), $classes)),
            $parameters !== null => $call->isFirstClassCallable() || $this->mayName(self::arranged($call->getArgs(), $parameters), (int) array_search('class', $parameters, true), $classes, true),
            default => null,
        };
    }

    /**
     * Decides about a call of a named method as if a class of PHP declared it.
     *
     * @param string $name Lower-case name.
     * @param Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $call Call.
     * @param array<string, true>|null $classes Classes of the source.
     * @param bool $database Whether a name the source does not show counts as that of a class.
     * @return bool|null Whether it may fill an object; null for other methods.
     */
    private function methodHydrates(string $name, Expr\CallLike $call, ?array $classes, bool $database): ?bool
    {
        if ($name === 'unserialize') {
            $own = $call instanceof Expr\StaticCall ? $call->class instanceof Node\Name && $call->class->toLowerString() !== 'parent' : $call->var instanceof Expr\Variable && $call->var->name === 'this';

            return !$own && ($call->isFirstClassCallable() || array_filter($call->getArgs(), static fn (Node\Arg $argument): bool => $argument->unpack || !LiteralValue::matches($argument->value)) !== []);
        }
        if ($call->isFirstClassCallable()) {
            return isset(self::FETCHING_METHODS[$name]) || (isset(self::MODE_METHODS[$name]) && $database) ? true : null;
        }
        if (isset(self::FETCHING_METHODS[$name])) {
            return $this->mayName(self::arranged($call->getArgs(), self::FETCHING_METHODS[$name]), 0, $classes, $database);
        }
        if (!isset(self::MODE_METHODS[$name])) {
            return null;
        }
        $arguments = self::arranged($call->getArgs(), self::MODE_METHODS[$name]);
        $class = count(self::MODE_METHODS[$name]);
        $creates = $arguments === null ? null : (isset($arguments[$class - 1]) ? $this->modeCreates($arguments[$class - 1]) : false);
        if ($creates === false) {
            return null;
        }

        return $this->mayName($arguments, $class, $classes, $creates ?? $database) ?: ($creates === true ? false : null);
    }

    /**
     * Arranges the arguments of a call as a function or method of PHP receives them.
     *
     * @param array<Node\Arg> $arguments Arguments.
     * @param list<string> $parameters Names of its parameters; more arguments may follow without a name.
     * @return array<int, Expr>|null Values by position, without those of parameters it does not have, which PHP rejects; null where one is unpacked.
     */
    private static function arranged(array $arguments, array $parameters): ?array
    {
        $values = [];
        foreach ($arguments as $position => $argument) {
            if ($argument->unpack) {
                return null;
            }
            $position = $argument->name === null ? $position : array_search($argument->name->toString(), $parameters, true);
            $values += $position === false ? [] : [$position => $argument->value];
        }

        return $values;
    }

    /**
     * Tells whether a fetch mode creates objects of a class or returns what a callable does.
     *
     * @param Expr $mode Argument in the place of a mode.
     * @return bool|null True for a number and the constants that do, false for the others and for text such as SQL, null where the source does not show it.
     */
    private function modeCreates(Expr $mode): ?bool
    {
        if ($mode instanceof Expr\BinaryOp\BitwiseOr) {
            $sides = [$this->modeCreates($mode->left), $this->modeCreates($mode->right)];

            return in_array(true, $sides, true) ? true : (in_array(null, $sides, true) ? null : false);
        }

        return match (true) {
            $this->namesMode($mode), $mode instanceof Node\Scalar\Int_ => true,
            $mode instanceof Expr\ClassConstFetch && $mode->name instanceof Node\Identifier && str_starts_with($mode->name->toLowerString(), 'fetch_') => false,
            $mode instanceof Node\Scalar\String_ => is_numeric($mode->value),
            $mode instanceof Expr\Array_, $mode instanceof Expr\Closure, $mode instanceof Expr\ArrowFunction => false,
            default => null,
        };
    }

    /**
     * Tells whether a node names a mode of PDO that creates objects or calls a callable.
     *
     * @param Node $node Any node.
     * @return bool True for the constants and for strings naming them.
     */
    private function namesMode(Node $node): bool
    {
        return match (true) {
            $node instanceof Expr\ClassConstFetch => $node->name instanceof Node\Identifier && in_array($node->name->toLowerString(), self::MODES, true),
            $node instanceof Node\Scalar\String_ => in_array(strtolower(substr((string) strrchr($node->value, ':'), 1)), self::MODES, true),
            default => false,
        };
    }

    /**
     * Tells whether the argument at a position may be the name of a class of the source or a callable it does not show.
     *
     * @param array<int, Expr>|null $arguments Arguments by the position of their parameters; null where the source does not show them.
     * @param int $position Position of the class.
     * @param array<string, true>|null $classes Classes of the source.
     * @param bool $uncertain Answer for an expression that is neither a class name nor a callable written in place.
     * @return bool False where the argument is missing or names another class.
     */
    private function mayName(?array $arguments, int $position, ?array $classes, bool $uncertain): bool
    {
        if ($arguments === null) {
            return $uncertain;
        }
        $value = $arguments[$position] ?? null;
        $name = $value === null ? null : LiteralClassName::of($value);

        return match (true) {
            $value === null, $value instanceof Expr\Closure, $value instanceof Expr\ArrowFunction, $value instanceof Expr\Array_, $value instanceof Node\Scalar\Int_ => false,
            $name !== null => $classes === null || isset($classes[$name]),
            default => $uncertain,
        };
    }

    /**
     * Tells whether a literal string among arguments names a class of the source.
     *
     * @param array<Node\Arg> $arguments Arguments of a call whose target is computed.
     * @param array<string, true>|null $classes Classes of the source.
     * @return bool True when some string, at any depth, does.
     */
    private function passesClassName(array $arguments, ?array $classes): bool
    {
        return (new NodeFinder())->findFirst($arguments, fn (Node $node): bool => $node instanceof Node\Scalar\String_ && isset($classes[LiteralClassName::of($node)])) !== null;
    }

    /**
     * Tells whether the options of unserialize() permit no class of the source.
     *
     * @param array<Node\Arg> $arguments Arguments of the call.
     * @param array<string, true>|null $classes Classes of the source.
     * @return bool True where `allowed_classes` is false or lists other classes by name, in options written in place.
     */
    private function excludesClasses(array $arguments, ?array $classes): bool
    {
        $options = count($arguments) === 2 && !$arguments[0]->unpack && !$arguments[1]->unpack && in_array($arguments[1]->name?->toString(), [null, 'options'], true) ? $arguments[1]->value : null;
        if (!$options instanceof Expr\Array_ || array_filter($options->items, static fn (Node\ArrayItem $item): bool => $item->unpack || !$item->key instanceof Node\Scalar\String_) !== []) {
            return false;
        }
        $allowed = array_values(array_filter($options->items, static fn (Node\ArrayItem $item): bool => $item->key->value === 'allowed_classes'));
        $value = count($allowed) === 1 ? $allowed[0]->value : null;
        if ($value instanceof Expr\Array_) {
            return array_filter($value->items, function (Node\ArrayItem $item) use ($classes): bool {
                $name = $item->unpack ? null : LiteralClassName::of($item->value);

                return $name === null || $classes === null || isset($classes[$name]);
            }) === [];
        }

        return $value instanceof Expr\ConstFetch && $value->name->toLowerString() === 'false';
    }

    /**
     * Lists the classes a file declares.
     *
     * @param list<Node> $nodes Nodes of the file.
     * @return array<string, true>|null Lower-case names; null when an alias may give one any other name.
     */
    public function declaredClasses(array $nodes): ?array
    {
        $finder = new NodeFinder();
        if ((new ClassAliasReader())->in($nodes) !== []) {
            return null;
        }
        $classes = [];
        foreach ($finder->findInstanceOf($nodes, Stmt\Class_::class) as $class) {
            $classes[strtolower($class->namespacedName?->toString() ?? $class->name?->toString() ?? '')] = true;
        }

        return $classes;
    }

    /**
     * Tells whether a node mentions a database driver that fetches rows into classes, or may create any object.
     *
     * @param Node $node Any node.
     * @return bool True for names and strings beginning with `PDO` or `mysqli` and for `new $class`.
     */
    public function mayProvideDatabase(Node $node): bool
    {
        $name = match (true) {
            $node instanceof Node\Name => $node->toString(),
            $node instanceof Node\Scalar\String_ => ltrim($node->value, '\\'),
            default => '',
        };

        return preg_match('/^(pdo|mysqli)/i', $name) === 1 || ($node instanceof Expr\New_ && $node->class instanceof Expr);
    }
}
