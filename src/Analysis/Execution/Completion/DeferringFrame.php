<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Completion;

use PHPVerify\Analysis\Data\CompletionData;

/**
 * Holds back every abrupt completion of a part of the code until it is known what happens next: until the finally block
 * of a try statement has run, or until an exploration of a loop is known to be the last one.
 */
final class DeferringFrame implements CompletionFrameInterface
{
    /** @var list<CompletionData> */
    private array $pending = [];

    /** @inheritDoc */
    public function receive(CompletionData $completion): ?CompletionData
    {
        $this->pending[] = $completion;

        return null;
    }

    /**
     * Returns the completions held back.
     *
     * @return list<CompletionData> Returns, exceptions, breaks and continues.
     */
    public function pending(): array
    {
        return $this->pending;
    }
}
