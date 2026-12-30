# Changelog

All notable changes to PHPVerify are documented in this file. The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](docs/versioning.md).

## [Unreleased]

## [1.0.0] - 2026-12-30

First release on Packagist, as `phpverify/phpverify`.

### Added

- Classes that are not `final`, with inheritance, abstract classes and `parent::` calls
- `float`, unions, `mixed`, untyped values and PHPDoc array shapes
- Class constants, casts, string interpolation, and more functions for strings, numbers, arrays and types
- Destructuring in `foreach`, and variables whose type changes in a loop
- Compound assignments and increments of properties, and `isset()`, `empty()` and `??` on them
- Classes without a constructor, verified through their property defaults
- Contracts that use imported and relative names
- A project search that resolves unqualified function calls and finds subclasses, with `acceptAssumptions` for gaps
- Counterexamples as PHP values, and `disproved` results for object states that can be reached
- Generated tests for each outcome and deciding operand, boundary values, and objects in further states
- JSON report fields `inputs`, `counterexampleKind`, `outcomes`, `obstacles`, `assumedUndeclared`, `classesExtendedIn`, `objectsCreatedAt` and `objectsChangedAt`
- `cache` in `phpverify.json` for solver answers

### Changed

- The package is named `phpverify/phpverify` instead of `jbumaniss/phpverify`. Namespaces and commands are unchanged.
- The PHP extensions `ctype`, `filter`, `json`, `mbstring` and `tokenizer` are declared as requirements.
- `nikic/php-parser` 5.6 or higher is required. Earlier versions cannot read PHP 8.5 syntax, so a subclass in such a file could be missed.
- Class trust is lost only for classes whose objects the code in question can reach, and also through reflection, `unserialize()`, database fetches, `eval`, rebound closures and escaping exceptions.
- A certain contract violation is `disproved` even if another input fails an operation. `verify` can therefore exit with 1 instead of 2.
- A condition on a float that may be `NAN` is `unknown`.
- Generated tests use snake case method names and other inputs.
- Reaching `memory_limit` or `max_execution_time` is reported as a problem with exit status 2.
- Extension interfaces for values, names, loops, contract expressions and class trust have changed.

### Fixed

- Methods could be `verified` although analysed code changed private state through callbacks, rebound closures, reflection, unserialization, database fetches or `clone()` with properties.
- A Z3 failure after the first query could leave `generate-tests` with exit status 0.
- PHP 8.5 deprecations could make the JSON report invalid.

### Upgrading from 0.12

1. Run `composer remove --dev jbumaniss/phpverify`, remove its entry under `repositories`, and run `composer require --dev phpverify/phpverify`.
2. Run `verify` again. Results that relied on untrusted objects can now be `unknown`; see [Trust](docs/objects.md#trust).
3. Run `generate-tests` and commit the result.
4. Adapt custom extensions to the current [extension points](docs/development.md#extending).

## [0.12.0] - 2026-12-29

- Added command help, `--version`, suggestions for mistyped arguments and summary lines in reports.
- Changed `generate-tests` to exit with 2 when Z3 does not work.

## [0.11.0] - 2026-12-28

- Added `#[Transition]`, queries in contracts, `self` types, class invariants in loops, and tests that compare object state.

## [0.10.3] - 2026-12-28

- Fixed class trust. Versions 0.6.0 to 0.10.2 could wrongly report `verified` for code that relies on object state.

## [0.10.2] - 2026-12-28

- Fixed class trust. Versions 0.6.0 to 0.10.1 could wrongly report `verified` for code that relies on object state.

## [0.10.1] - 2026-12-26

- Fixed generated tests and counterexamples.

## [0.10.0] - 2026-12-26

- Added enums and generated PHPUnit tests.

## [0.9.0] - 2026-12-26

- Added verification across files, `phpverify.json`, JSON reports, default parameter values, and Laravel and Symfony commands.

## [0.8.0] - 2026-12-26

- Added `switch`, `match`, ternaries, `throw` expressions and loose comparison.

## [0.7.0] - 2026-12-26

- Added exceptions, `#[Throws]` and `void` functions.

## [0.6.1] - 2026-12-26

- Fixed named arguments of constructors and instance methods, which could lead to a wrong `verified` result.

## [0.6.0] - 2026-12-26

- Added classes, `#[Invariant]`, `#[Modifies]` and interface contracts.

## [0.5.0] - 2026-12-23

- Added strings, arrays, `foreach` and nullable types.

## [0.4.0] - 2026-12-23

- Added loops with invariants and termination measures.

## [0.3.0] - 2026-12-23

- Added function calls and integer functions.

## [0.2.0] - 2026-12-22

- Added further integer operators and side effects in expressions.

## [0.1.0] - 2026-12-22

- Initial release.

[Unreleased]: https://github.com/jbdevelop-online/phpverify/compare/v1.0.0...HEAD
[1.0.0]: https://github.com/jbdevelop-online/phpverify/compare/v0.12.0...v1.0.0
[0.12.0]: https://github.com/jbdevelop-online/phpverify/compare/v0.11.0...v0.12.0
[0.11.0]: https://github.com/jbdevelop-online/phpverify/compare/v0.10.3...v0.11.0
[0.10.3]: https://github.com/jbdevelop-online/phpverify/compare/v0.10.2...v0.10.3
[0.10.2]: https://github.com/jbdevelop-online/phpverify/compare/v0.10.1...v0.10.2
[0.10.1]: https://github.com/jbdevelop-online/phpverify/compare/v0.10.0...v0.10.1
[0.10.0]: https://github.com/jbdevelop-online/phpverify/compare/v0.9.0...v0.10.0
[0.9.0]: https://github.com/jbdevelop-online/phpverify/compare/v0.8.0...v0.9.0
[0.8.0]: https://github.com/jbdevelop-online/phpverify/compare/v0.7.0...v0.8.0
[0.7.0]: https://github.com/jbdevelop-online/phpverify/compare/v0.6.1...v0.7.0
[0.6.1]: https://github.com/jbdevelop-online/phpverify/compare/v0.6.0...v0.6.1
[0.6.0]: https://github.com/jbdevelop-online/phpverify/compare/v0.5.0...v0.6.0
[0.5.0]: https://github.com/jbdevelop-online/phpverify/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/jbdevelop-online/phpverify/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/jbdevelop-online/phpverify/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/jbdevelop-online/phpverify/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/jbdevelop-online/phpverify/releases/tag/v0.1.0
