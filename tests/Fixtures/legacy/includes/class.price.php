<?php
if (!defined('APP_ROOT')) die('No direct access');

#[\PHPVerify\Invariant('$this->cents >= 0')]
final class price
{
    #[\PHPVerify\Requires('$cents >= 0')]
    #[\PHPVerify\Ensures('$this->cents === $cents')]
    public function __construct(private int $cents) {}

    #[\PHPVerify\Ensures('$result === $this->cents')]
    #[\PHPVerify\Ensures('$result >= 0')]
    public function cents(): int
    {
        return $this->cents;
    }

    #[\PHPVerify\Ensures('$result === ($this->cents >= $other->cents)')]
    public function covers(Price $other): bool
    {
        return $this->cents >= $other->cents();
    }

    #[\PHPVerify\Ensures('$result === ($this->cents > $other->cents)')]
    public function exceeds(Price $other): bool
    {
        return $this->cents >= $other->cents;
    }
}

final class price_label
{
    private $price;

    public function __construct($price) { $this->price = $price; }
    public function __toString() { return sprintf('%.2f', $this->price->cents() / 100); }

    #[\PHPVerify\Ensures('$result === 2')]
    public function decimals(): int { return 2; }
}

#[\PHPVerify\Requires('$cents >= 0')]
#[\PHPVerify\Ensures('$result->cents() === $cents')]
function make_price(int $cents): Price
{
    return new PRICE($cents);
}

function price_format($p) { return (string) new price_label($p); }
