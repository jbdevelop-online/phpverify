<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use RuntimeException;

/**
 * Reports that a source is no valid PHP, so that it declares nothing.
 */
final class UnloadableException extends RuntimeException
{
    /**
     * @param int|null $archive Where data that may hold other sources may begin, or null without such data.
     */
    public function __construct(public readonly ?int $archive = null)
    {
        parent::__construct('The source is no valid PHP.');
    }
}
