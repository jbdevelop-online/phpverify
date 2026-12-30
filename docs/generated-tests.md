# Generated tests

`generate-tests` verifies the selected files and writes PHPUnit tests for the verified declarations. Configure `tests` in [`phpverify.json`](usage.md#configuration), and install PHPUnit 10 or later. Composer must load the tested code and the tests:

```json
{
    "autoload": {"files": ["src/Pricing/discounted.php"]},
    "autoload-dev": {"psr-4": {"Tests\\": "tests/"}}
}
```

```bash
vendor/bin/phpverify generate-tests
vendor/bin/phpunit tests/Contract
```

The tests run your code with selected inputs. They sample the contract and do not replace the proof.

## What is tested

- **Inputs** cover the outcomes of a function, the operands that decide its conditions, and boundary values.
- **Objects** are created with verified public constructors and brought into further states with verified public methods.
- **Results, exceptions and visible state** are asserted only where the contract allows exactly one value. Other inputs are skipped, and the report gives the reason.

The JSON report lists each outcome under `outcomes` as `covered`, `unreachable` or `unresolved`. The search is limited in time, inputs and method calls, and does not divide loops or results of calls into outcomes.

## Files

- Edited and handwritten files are never changed. `--overwrite=FILE` replaces the one named.
- Obsolete files are reported, not deleted.
- Existing tests are retained when the solver does not decide them again. `--check` does not accept them as current.
- The code follows the `laravel` preset of Laravel Pint. Exclude the directory from other formatters.

Commit the generated files, and use the same Z3 version everywhere for reproducible output.
