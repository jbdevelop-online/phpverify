# Supported PHP

Everything not listed here gives `unknown`. See [Objects](objects.md) for classes.

## Types

| Type | Semantics |
| --- | --- |
| `int` | 64-bit. A possible overflow gives `unknown`. |
| `float` | Binary floating point with PHP's rounding, infinities and `NAN`; never exact decimals |
| `bool`, `null`, nullable types | As in PHP |
| `string` | Sequence of bytes; lengths and offsets count bytes |
| `array` | Ordered map with PHP's key conversion. Element types come from PHPDoc. |
| Enums | Unit and backed enums declared in the source |
| Classes | Declared in the source; see [Objects](objects.md) |
| Unions, `mixed`, no type | Usable as one type after a test that excludes the others, such as `is_int($x)` or `$x !== false` |

PHPDoc arrays support `T[]`, `list<T>`, `non-empty-list<T>`, `array<K, T>`, `non-empty-array<K, T>`, shapes such as `array{id: int, name?: string}`, unions and `mixed`. Arrays must not contain PHP references.

## Expressions and statements

- Arithmetic `+`, `-`, `*`, `/`, `%`, unary minus, increments and compound assignments. Integer division with `/` must be exact.
- Comparisons, `<=>`, `===`, `!==`, and `==` and `!=` where no conversion between numbers and strings is needed
- `&&`, `||`, `!`, ternaries, `??`, `??=` on properties, `isset()`, `empty()`, `match` and `throw` expressions
- Casts of scalars, string concatenation, interpolation and offsets
- Array literals, reads, writes, appends and `unset()`. A read must be proved to find its key.
- `if`, `switch`, `while`, `do`, `for`, `foreach` by value, `break`, `continue` and `return`
- `throw`, `try`, `catch` and `finally`
- Class constants with a certain value, and `PHP_INT_MAX`, `PHP_INT_MIN`, `PHP_INT_SIZE`, `PHP_FLOAT_EPSILON`, `PHP_FLOAT_MAX`, `PHP_FLOAT_MIN`, `INF`, `NAN` and `M_PI`

Division by zero, reads of missing keys or variables, and conditions on a float that may be `NAN` must be excluded, or the result is `unknown`.

## Built-in functions

| Group | Functions |
| --- | --- |
| Numbers | `abs`, `intdiv`, `min`, `max`, `floor`, `ceil`, `round`, `sqrt`, `is_nan`, `is_infinite`, `is_finite` |
| Types | `is_null`, `is_bool`, `is_int`, `is_float`, `is_string`, `is_array`, `is_object`, `is_scalar`, `is_numeric`, `intval`, `floatval`, `strval`, `boolval` |
| Strings | `strlen`, `str_contains`, `str_starts_with`, `str_ends_with`, `strpos`, `substr`, `trim`, `ltrim`, `rtrim`, `strtolower`, `strtoupper`, `implode` |
| Arrays | `count`, `array_key_exists`, `key_exists`, `array_is_list`, `array_keys`, `array_values`, strict `in_array` |
| Possible results only | `number_format`, `preg_match` without groups, `time`, `date`, `strtotime` |

`min()` and `max()` take integers. `round()` with a precision is known only approximately. Arguments must be positional.

## Function calls

A call is verified through the contract of the called function, not its body. The function must be declared in the selected files, have a contract and be verified in the same run. The caller must establish its preconditions, and knows only its postconditions afterwards.

Default parameter values are supported when they consist of literals, constants and operators. Recursion, variadic and by-reference parameters, named and unpacked arguments, dynamic calls and first-class callables are not.

## Loops

Loops are verified through [invariants and measures](contracts.md#loops), which are not inferred. Without a measure that decreases, termination and therefore the result are `unknown`. `goto` and iteration by reference or over objects are not supported.

## Enums

Supported are cases, `===`, `match`, `->name`, `->value`, `cases()`, `from()`, `tryFrom()` and methods with contracts. Enums with traits are not supported.

## Exceptions

PHP's common exceptions, and classes in the source that extend one and have an empty body, can be thrown and caught. Messages and codes are not modelled. Runtime errors, such as a division by zero, cannot be caught; they must be excluded.

## Limits

An analysis ends as `unknown` when it exceeds one of these limits:

| Limit | Default |
| --- | --- |
| Steps across all paths of a function | 2048 |
| Syntax nodes per statement or contract | 4096 |
| Size of one compiled expression | 64 KiB |
| Accumulated size per function | 16 MiB |

They can be changed through [`AnalysisLimitsPolicy`](development.md#extending). Products of variables, several float operations and statements about all elements of an array are often too hard for the solver.
