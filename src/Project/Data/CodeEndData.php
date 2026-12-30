<?php

declare(strict_types=1);

namespace PHPVerify\Project\Data;

/**
 * Where the code of a source ends before its text does.
 */
final readonly class CodeEndData
{
    /**
     * @param int $position First byte after it.
     * @param bool $isHalted Whether `__halt_compiler` ends it, not something that no PHP code contains.
     */
    public function __construct(public int $position, public bool $isHalted) {}
}
