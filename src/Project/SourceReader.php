<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use PhpParser\Error;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPVerify\Contract\SelfTypeResolver;
use PHPVerify\Project\Data\ParsedSourceData;

/**
 * Parses files and resolves their names, `self` in classes included, except for functions whose declaration depends on other files.
 */
final readonly class SourceReader
{
    private Parser $parser;

    /**
     * @param Parser|null $parser Source parser; null uses the host PHP version.
     * @param MemoryBudget $memory Refuses files that take more memory than there is.
     */
    public function __construct(?Parser $parser = null, private MemoryBudget $memory = new MemoryBudget())
    {
        $this->parser = $parser ?? (new ParserFactory())->createForHostVersion();
    }

    /**
     * Parses a file.
     *
     * @param string $source PHP source.
     * @param string|null $path Path its nodes name as their place; null for none.
     * @return ParsedSourceData Syntax tree.
     * @throws Error When the source is not valid PHP.
     * @throws MemoryLimitException When the source is too large for `memory_limit`.
     */
    public function read(string $source, ?string $path = null): ParsedSourceData
    {
        $this->memory->admit($source, $path);
        $names = new NameResolver();
        $nodes = $this->parser->parse($source) ?? [];
        $isAmbiguous = $this->isAmbiguous();

        return new ParsedSourceData(array_values((new NodeTraverser($names, new SelfTypeResolver($names->getNameContext()), new PlaceRecorder($path)))->traverse($nodes)), $isAmbiguous);
    }

    /**
     * Tells whether the source parsed last has a short opening tag outside PHP code.
     *
     * Such a tag starts code or is text, depending on the setting `short_open_tag` of the application. The tokens show the
     * first one under either setting of the host.
     *
     * @return bool True when the source can be read in two ways.
     */
    private function isAmbiguous(): bool
    {
        foreach ($this->parser->getTokens() as $token) {
            if ($token->is(T_OPEN_TAG) && $token->text === '<?' || $token->is(T_INLINE_HTML) && str_contains($token->text, '<?')) {
                return true;
            }
        }

        return false;
    }
}
