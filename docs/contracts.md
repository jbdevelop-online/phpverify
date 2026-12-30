# Contracts

Contracts are PHP expressions in attributes. They use the parameters, `$result`, `$this` and `\PHPVerify\old()`, and compute with mathematical integers. Only declarations with contracts are verified, and each needs at least one `#[Ensures]`.

```php
use PHPVerify\Ensures;
use PHPVerify\Requires;
use PHPVerify\Throws;

final class InsufficientStock extends \DomainException {}

#[Requires('$quantity > 0')]
#[Ensures('$result === $stock - $quantity && $result >= 0')]
#[Throws(InsufficientStock::class, ensures: '$quantity > $stock')]
function take(int $stock, int $quantity): int
{
    if ($quantity > $stock) {
        throw new InsufficientStock('Not enough stock');
    }

    return $stock - $quantity;
}
```

- Attributes are repeatable, and all conditions must hold.
- Parameters in a contract have their original values.
- Names are resolved as in the surrounding code. `static` and `parent` are not supported.
- A contract may call [query methods](objects.md#queries), but no other methods or functions except supported PHP functions.
- An exception that no `#[Throws]` permits makes the result `unknown`.

## Loops

Declare what holds before each iteration, and an integer that decreases:

```php
#[Requires('$n >= 0 && $n <= 1000')]
#[Ensures('2 * $result === $n * ($n - 1)')]
function series(int $n): int
{
    $sum = 0;
    /**
     * @invariant 0 <= $i && $i <= $n
     * @invariant 2 * $sum === $i * ($i - 1)
     * @variant $n - $i
     */
    for ($i = 0; $i < $n; $i++) {
        $sum += $i;
    }

    return $sum;
}
```

Code after the loop knows only the invariant about the variables the loop changes. `foreach` needs no `@variant`; `\PHPVerify\position()` is the number of entries already visited. `\PHPVerify\nextKey($array)` is the key that `$array[] = ...` would use.

## Recommendations

- State the exact result where possible. `$result >= 0` permits many wrong implementations and gives no generated tests.
- Write the contract from the requirement, not from the code.
- Do not narrow `#[Requires]` only to obtain `verified`; every caller must meet it.
- State what holds after an exception, including what stays unchanged.
- Review changes to contracts and exclusions like code.

## Existing applications

Start with one directory of small decisions, such as prices, limits and permissions. Namespaces, Composer and strict types are not required, and single files can be verified by name.

PHPDoc is not trusted for values without a native type, so test their type before using them. Exclude dispatchers, hydrators and similar code that may write private state, after checking that it leaves the verified objects alone; see [Trust](objects.md#trust).
