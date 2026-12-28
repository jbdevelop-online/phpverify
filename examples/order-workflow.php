<?php

declare(strict_types=1);

namespace Workflow;

use PHPVerify\Ensures;
use PHPVerify\Invariant;
use PHPVerify\Modifies;
use PHPVerify\Requires;
use PHPVerify\Throws;
use PHPVerify\Transition;

enum OrderStatus
{
    case Draft;
    case Confirmed;
    case Shipped;
    case Cancelled;
}

final class StepNotAllowed extends \DomainException {}

/**
 * An order is confirmed with a total above zero, which is fixed from then on.
 * Shipped and cancelled orders stay as they are.
 */
#[Invariant('$this->total >= 0 && $this->total <= 1000000')]
#[Invariant('$this->total > 0 || $this->status === \Workflow\OrderStatus::Draft || $this->status === \Workflow\OrderStatus::Cancelled')]
#[Transition('\PHPVerify\old($this->status) === \Workflow\OrderStatus::Draft || $this->total === \PHPVerify\old($this->total)')]
#[Transition('\PHPVerify\old($this->status) !== \Workflow\OrderStatus::Shipped || $this->status === \Workflow\OrderStatus::Shipped')]
#[Transition('\PHPVerify\old($this->status) !== \Workflow\OrderStatus::Cancelled || $this->status === \Workflow\OrderStatus::Cancelled')]
final class Order
{
    private OrderStatus $status;
    private int $total;

    #[Ensures('$this->status === \Workflow\OrderStatus::Draft && $this->total === 0')]
    public function __construct()
    {
        $this->status = OrderStatus::Draft;
        $this->total = 0;
    }

    #[Ensures('$result === $this->status')]
    public function status(): OrderStatus
    {
        return $this->status;
    }

    #[Ensures('$result === $this->total')]
    public function total(): int
    {
        return $this->total;
    }

    #[Ensures('$result === ($this->status === \Workflow\OrderStatus::Draft || $this->status === \Workflow\OrderStatus::Confirmed)')]
    public function isCancellable(): bool
    {
        return $this->status === OrderStatus::Draft || $this->status === OrderStatus::Confirmed;
    }

    #[Requires('$this->status() === \Workflow\OrderStatus::Draft')]
    #[Requires('$amount > 0 && $amount <= 1000000 - $this->total()')]
    #[Modifies('$this->total')]
    #[Ensures('$this->total === \PHPVerify\old($this->total) + $amount')]
    public function add(int $amount): void
    {
        $this->total = $this->total + $amount;
    }

    #[Modifies('$this->status')]
    #[Ensures('\PHPVerify\old($this->status) === \Workflow\OrderStatus::Draft && $this->total > 0 && $this->status === \Workflow\OrderStatus::Confirmed')]
    #[Throws(StepNotAllowed::class, ensures: '($this->status !== \Workflow\OrderStatus::Draft || $this->total === 0) && $this->status === \PHPVerify\old($this->status)')]
    public function confirm(): void
    {
        if ($this->status !== OrderStatus::Draft || $this->total === 0) {
            throw new StepNotAllowed('Only a draft with items can be confirmed.');
        }

        $this->status = OrderStatus::Confirmed;
    }

    #[Modifies('$this->status')]
    #[Ensures('\PHPVerify\old($this->status) === \Workflow\OrderStatus::Confirmed && $this->status === \Workflow\OrderStatus::Shipped')]
    #[Throws(StepNotAllowed::class, ensures: '$this->status !== \Workflow\OrderStatus::Confirmed && $this->status === \PHPVerify\old($this->status)')]
    public function ship(): void
    {
        if ($this->status !== OrderStatus::Confirmed) {
            throw new StepNotAllowed('Only a confirmed order can be shipped.');
        }

        $this->status = OrderStatus::Shipped;
    }

    #[Modifies('$this->status')]
    #[Ensures('$result === \PHPVerify\old($this->isCancellable())')]
    #[Ensures('!$result || $this->status === \Workflow\OrderStatus::Cancelled')]
    #[Ensures('$result || $this->status === \PHPVerify\old($this->status)')]
    public function cancel(): bool
    {
        if (!$this->isCancellable()) {
            return false;
        }

        $this->status = OrderStatus::Cancelled;

        return true;
    }
}

#[Requires('$amount > 0 && $amount <= 1000000')]
#[Ensures('$result->status() === \Workflow\OrderStatus::Shipped && $result->total() === $amount')]
function fulfil(int $amount): Order
{
    $order = new Order();
    $order->add($amount);
    $order->confirm();
    $order->ship();
    $order->cancel();

    return $order;
}
