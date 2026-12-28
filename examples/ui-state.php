<?php

declare(strict_types=1);

namespace Ui;

use PHPVerify\Ensures;
use PHPVerify\Invariant;
use PHPVerify\Modifies;
use PHPVerify\Requires;
use PHPVerify\Transition;

enum Phase
{
    case Idle;
    case Loading;
    case Ready;
    case Failed;
}

/**
 * The state behind a search screen, without anything about how it is drawn.
 * Each search has a number, so that an answer to an earlier one is ignored.
 */
#[Invariant('$this->request >= 0 && $this->request <= 1000000 && $this->results >= 0')]
#[Invariant('$this->results === 0 || $this->phase === \Ui\Phase::Ready')]
#[Invariant('($this->selected ?? 0) >= 0 && ($this->selected ?? -1) < $this->results')]
#[Transition('$this->request >= \PHPVerify\old($this->request)')]
#[Transition('$this->phase === \PHPVerify\old($this->phase) || $this->phase === \Ui\Phase::Loading || \PHPVerify\old($this->phase) === \Ui\Phase::Loading')]
final class SearchScreen
{
    private Phase $phase;
    private int $request;
    private int $results;
    private ?int $selected;

    #[Ensures('$this->phase === \Ui\Phase::Idle && $this->request === 0 && $this->results === 0 && $this->selected === null')]
    public function __construct()
    {
        $this->phase = Phase::Idle;
        $this->request = 0;
        $this->results = 0;
        $this->selected = null;
    }

    #[Ensures('$result === $this->phase')]
    public function phase(): Phase
    {
        return $this->phase;
    }

    #[Ensures('$result === $this->request')]
    public function request(): int
    {
        return $this->request;
    }

    #[Ensures('$result === $this->results')]
    public function results(): int
    {
        return $this->results;
    }

    #[Ensures('$result === $this->selected')]
    public function selected(): ?int
    {
        return $this->selected;
    }

    #[Ensures('$result === ($this->phase === \Ui\Phase::Loading && $request === $this->request)')]
    public function awaits(int $request): bool
    {
        return $this->phase === Phase::Loading && $request === $this->request;
    }

    #[Requires('$this->request() < 1000000')]
    #[Modifies('$this')]
    #[Ensures('$result === \PHPVerify\old($this->request) + 1 && $this->awaits($result)')]
    #[Ensures('$this->results === 0 && $this->selected === null')]
    public function search(): int
    {
        $this->phase = Phase::Loading;
        $this->request = $this->request + 1;
        $this->results = 0;
        $this->selected = null;

        return $this->request;
    }

    #[Requires('$results >= 0')]
    #[Modifies('$this->phase')]
    #[Modifies('$this->results')]
    #[Ensures('$result === \PHPVerify\old($this->awaits($request))')]
    #[Ensures('!$result || ($this->phase === \Ui\Phase::Ready && $this->results === $results)')]
    #[Ensures('$result || ($this->phase === \PHPVerify\old($this->phase) && $this->results === \PHPVerify\old($this->results))')]
    public function succeed(int $request, int $results): bool
    {
        if (!$this->awaits($request)) {
            return false;
        }

        $this->phase = Phase::Ready;
        $this->results = $results;

        return true;
    }

    #[Modifies('$this->phase')]
    #[Ensures('$result === \PHPVerify\old($this->awaits($request))')]
    #[Ensures('!$result || $this->phase === \Ui\Phase::Failed')]
    #[Ensures('$result || $this->phase === \PHPVerify\old($this->phase)')]
    public function fail(int $request): bool
    {
        if (!$this->awaits($request)) {
            return false;
        }

        $this->phase = Phase::Failed;

        return true;
    }

    #[Requires('$index >= 0 && $index < $this->results()')]
    #[Modifies('$this->selected')]
    #[Ensures('$this->selected === $index')]
    public function select(int $index): void
    {
        $this->selected = $index;
    }
}

#[Requires('$early >= 0 && $late >= 0')]
#[Ensures('$result === $late')]
function searchTwice(int $early, int $late): int
{
    $screen = new SearchScreen();
    $first = $screen->search();
    $second = $screen->search();
    $screen->succeed($second, $late);
    $screen->succeed($first, $early);

    return $screen->results();
}
