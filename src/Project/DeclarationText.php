<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use PHPVerify\Project\Data\OpenNamesData;

/**
 * What the text of a file allows it to declare, without parsing it. Every answer errs towards more.
 */
final readonly class DeclarationText
{
    /** All bytes that PHP allows in no name. */
    private const string SEPARATORS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\t\n\x0b\x0c\r\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f !\"#$%&'()*+,-./:;<=>?@[\\]^`{|}~\x7f";

    /** Whitespace and comments. */
    private const string GAP = '(?:\s|/\*.*?\*/|(?://|\#)[^\r\n]*[\r\n])*';

    /** A name, qualified or not. */
    private const string NAME = '([\w\\\\\x80-\xff]+)';

    /**
     * @param string $source Contents of the file.
     */
    public function __construct(private string $source) {}

    /**
     * Selects the namespaces in which the file may declare functions.
     *
     * @param OpenNamesData $open Names of the source.
     * @return list<string> Lower-case names of those that the text may name in a namespace declaration, if it may declare a function at all.
     */
    public function functionNamespaces(OpenNamesData $open): array
    {
        if ($open->namespaces === [] || stripos($this->source, 'function') === false || stripos($this->source, 'namespace') === false) {
            return [];
        }

        return self::selected($open->namespaces, $this->matches('\bnamespace(?=' . self::GAP . self::NAME . ')'));
    }

    /**
     * Selects the classes that the file may extend or give another name.
     *
     * @param OpenNamesData $open Names of the source.
     * @return list<string> Lower-case fully qualified names of those that the text names where it could mean one of them.
     */
    public function extendedClasses(OpenNamesData $open): array
    {
        if ($open->classes === [] || (stripos($this->source, 'extends') === false && stripos($this->source, 'class_alias') === false)) {
            return [];
        }
        $parents = $this->matches('\bextends(?=' . self::GAP . self::NAME . ')');
        $renamed = $this->matches(self::NAME . '(?=' . self::GAP . '\bas\b)');
        $aliased = stripos($this->source, 'class_alias') === false ? [] : array_fill_keys($this->names(), true);
        $names = $parents === null || $renamed === null ? null : $parents + $renamed + $aliased;
        $last = [];
        foreach ($names ?? [] as $name => $_) {
            $last[substr((string) strrchr("\\{$name}", '\\'), 1)] = true;
        }

        return array_merge(...array_map(static fn (string $name): array => $open->classes[$name], self::selected($open->classes, $names === null ? null : $last)));
    }

    /**
     * Lists the functions the file may declare in the namespaces of a source: every name in it, if it names the namespace.
     *
     * @param OpenNamesData $open Names of the source.
     * @return list<string> Lower-case fully qualified function names.
     */
    public function functions(OpenNamesData $open): array
    {
        $namespaces = $this->functionNamespaces($open);
        $names = $namespaces === [] ? [] : $this->names();

        return array_merge(...array_map(static fn (string $namespace): array => array_map(static fn (string $name): string => "{$namespace}\\{$name}", $names), $namespaces));
    }

    /**
     * Lists everything in the text that could be a name.
     *
     * @return list<string> Lower-case names without namespaces.
     */
    private function names(): array
    {
        $names = [];
        for ($name = strtok(strtolower($this->source), self::SEPARATORS); $name !== false; $name = strtok(self::SEPARATORS)) {
            $names[$name] = true;
        }

        return array_map(strval(...), array_keys($names));
    }

    /**
     * Finds names at certain places of the text.
     *
     * @param string $pattern Regular expression whose first group is a name.
     * @return array<string, true>|null Lower-case names as keys, or null when the text is too long to tell.
     */
    private function matches(string $pattern): ?array
    {
        return preg_match_all("~{$pattern}~is", $this->source, $matches) === false ? null : array_fill_keys(array_map(strtolower(...), $matches[1]), true);
    }

    /**
     * Selects the wanted names among those found.
     *
     * @param array<string, mixed> $wanted Wanted names as keys.
     * @param array<string, true>|null $found Found names as keys; null when all may occur.
     * @return list<string> Wanted names that may occur.
     */
    private static function selected(array $wanted, ?array $found): array
    {
        return array_map(strval(...), array_keys($found === null ? $wanted : array_intersect_key($wanted, $found)));
    }
}
