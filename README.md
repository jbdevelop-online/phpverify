# PHPVerify

[![Latest Version](https://img.shields.io/packagist/v/phpverify/phpverify.svg)](https://packagist.org/packages/phpverify/phpverify)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

PHPVerify proves that PHP functions and methods satisfy contracts written as attributes. It reads your code without running it, explores its paths symbolically and checks them with the [Z3](https://github.com/Z3Prover/z3) solver. It can also generate PHPUnit tests from verified contracts.

```php
#[Requires('$price >= 0 && $discount >= 0')]
#[Ensures('$result === ($discount >= $price ? 0 : $price - $discount)')]
function discounted(int $price, int $discount): int
{
    return \max(0, $price - $discount);
}
```

## Requirements

- 64-bit PHP 8.3 or higher with `ctype`, `filter`, `json`, `mbstring` and `tokenizer`
- The `z3` executable

## Installation

```bash
composer require --dev phpverify/phpverify
```

Install Z3 with `brew install z3` on macOS or `sudo apt install z3` on Debian and Ubuntu. PHPVerify runs the `z3` in `PATH`, or the executable named by the `PHPVERIFY_Z3` environment variable.

## Usage

Add a contract, for example in `src/Pricing/discounted.php`:

```php
<?php

namespace App\Pricing;

use PHPVerify\Ensures;
use PHPVerify\Requires;

#[Requires('$price >= 0 && $discount >= 0')]
#[Ensures('$result === ($discount >= $price ? 0 : $price - $discount)')]
function discounted(int $price, int $discount): int
{
    return \max(0, $price - $discount);
}
```

Create `phpverify.json` in the project root:

```json
{
    "paths": ["src"],
    "tests": {"path": "tests/Contract", "namespace": "Tests\\Contract"}
}
```

Verify the contracts:

```bash
vendor/bin/phpverify verify
```

```text
src/Pricing/discounted.php:8 App\Pricing\discounted [verified] All postconditions hold within the supported model.
```

Generate PHPUnit tests, or check that they are current:

```bash
vendor/bin/phpverify generate-tests
vendor/bin/phpverify generate-tests --check
```

See [Usage](docs/usage.md) for options, configuration and reports.

### Contracts

| Attribute | States |
| --- | --- |
| `#[Requires]` | What must hold when the function is called |
| `#[Ensures]` | What holds when it returns `$result` |
| `#[Throws]` | Which exceptions may leave it |
| `#[Modifies]` | Which existing objects or properties it may change |
| `#[Invariant]` | What always holds for the objects of a class |
| `#[Transition]` | How a method call may change an object |

`\PHPVerify\old()` gives a value from before the call:

```php
#[Invariant('$this->balance >= 0')]
final class Account
{
    #[Requires('$balance >= 0')]
    #[Ensures('$this->balance === $balance')]
    public function __construct(private int $balance) {}

    #[Requires('$amount > 0 && $amount <= $this->balance')]
    #[Modifies('$this->balance')]
    #[Ensures('$this->balance === \PHPVerify\old($this->balance) - $amount')]
    public function withdraw(int $amount): void
    {
        $this->balance -= $amount;
    }
}
```

See [Contracts](docs/contracts.md) and the [examples](examples).

### Laravel and Symfony

Optional commands are available for both frameworks. See [Laravel and Symfony](docs/frameworks.md).

## Results

| Result | Meaning | Exit status |
| --- | --- | --- |
| `verified` | The contract holds for every input the preconditions allow. | 0 |
| `disproved` | The contract is violated. The report shows a counterexample. | 1 |
| `unknown` | Neither was established. The report gives the reason. | 2 |

A `verified` result assumes that:

- callers outside the analysed code meet the preconditions, including PHPDoc types of arrays;
- code outside the run does not write private state, for example by reflection;
- the declarations found are the ones PHP loads;
- PHPVerify, Z3 and PHP work correctly.

It does not show that the contract expresses the intended requirement.

## Limitations

Unsupported code is `unknown`, never `verified`. This includes:

- calls of functions and methods without a verified contract, except [supported PHP functions](docs/supported-php.md#built-in-functions);
- recursion, references, generators, dynamic calls, and named or unpacked arguments;
- objects of classes with traits, property hooks, magic accessors or destructors, interface types, `clone` and `instanceof`;
- loops without the invariants a proof needs;
- possible integer overflow, and queries the solver cannot decide in time.

Databases, input and output, concurrency and framework behaviour are not modelled. See [Supported PHP](docs/supported-php.md) and [Objects](docs/objects.md) for the exact scope.

## Testing

```bash
composer test
```

The tests need Z3. See [Development](docs/development.md) for Docker and extension points.

## Changelog

See [CHANGELOG](CHANGELOG.md) and [Versioning](docs/versioning.md).

## License

The MIT License. See [LICENSE](LICENSE).
