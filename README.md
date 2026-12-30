# PHPVerify

Experimental, framework-independent verification of PHP functions against explicit contracts. PHPVerify parses source without executing it and checks symbolic execution paths with Z3.

## Release status

The current release line is **0.12**, an experimental release of the symbolic verification engine that makes it easier to start and to use: a quick start, help and version of the command, corrections for mistyped arguments, one clear message for a Z3 that is missing or fails a trivial query, and reasons for results that are unknown because of code elsewhere. What can be verified is the same as in 0.11. It verifies the [supported subset](#supported-subset) only and has not been independently validated; do not use it as the only evidence of correctness in production. Changes are listed in [CHANGELOG.md](CHANGELOG.md).

## Requirements

- 64-bit PHP 8.3+
- Composer
- Z3 executable on PATH (or set `PHPVERIFY_Z3`)

```sh
composer install
php bin/phpverify verify examples/reservation.php
composer test
```

## Installation

The package is not yet published on Packagist. Install a tagged release from its Git repository, in the directory of your `composer.json`. The package is named `jbumaniss/phpverify`; its repository belongs to the GitHub account `jbdevelop-online`, and the two names need not agree:

```sh
composer config repositories.phpverify git https://github.com/jbdevelop-online/phpverify.git
composer require --dev jbumaniss/phpverify:^0.12
```

This needs the `git` executable but no GitHub account or token. With the repository type `vcs` instead of `git`, Composer reads every tag and branch through the GitHub API, whose limit for anonymous requests one installation can exhaust; use it only with a [GitHub token](https://getcomposer.org/doc/articles/authentication-for-private-packages.md#github-oauth) configured in Composer.

Before 1.0, `^0.12` accepts patch releases of 0.12 only; a new minor release must be required explicitly.

### Installing Z3

PHPVerify runs the `z3` executable found in `PATH`, or the one the environment variable `PHPVERIFY_Z3` names. It is needed wherever `verify` or `generate-tests` runs, not where only the generated tests run.

- **Local development:** `brew install z3` on macOS, `sudo apt install z3` on Debian and Ubuntu, or a [release](https://github.com/Z3Prover/z3/releases) for other systems.
- **Docker:** install it in the image or build stage used for development and tests, not in the production one. In a Debian-based image such as `php:8.4-cli`:

  ```dockerfile
  RUN apt-get update && apt-get install -y --no-install-recommends z3 && rm -rf /var/lib/apt/lists/*
  ```

- **Continuous integration:** run the checks in that image, or install the package before them, for example with `sudo apt-get update && sudo apt-get install -y z3` on an Ubuntu runner.

Use the same Z3 version everywhere: another version can decide other queries within the time limit and so select other test inputs, which `generate-tests --check` reports. `z3 --version` shows it.

## Quick start

1. Install the package as above, and [Z3](#installing-z3).
2. State what one small function does. Save this as `src/Pricing/discounted.php`:

   ```php
   <?php

   declare(strict_types=1);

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

3. Name the directories with contracts, and the place of generated tests, in `phpverify.json`:

   ```json
   {
       "paths": ["src/Pricing"],
       "tests": {"path": "tests/Contract", "namespace": "Tests\\Contract"}
   }
   ```

4. Verify:

   ```sh
   vendor/bin/phpverify verify
   ```

   ```text
   src/Pricing/discounted.php:10 App\Pricing\discounted [verified] All postconditions hold within the supported model.
   Declarations: 1 (1 verified, 0 disproved, 0 unknown). Problems: 0.
   ```

   Replace `max` by `min` to see a contract disproved with a counterexample.

5. Generate PHPUnit tests that run the real code, and commit them. Composer must load the function and the tests: list the file under `autoload.files`, and `"Tests\\": "tests/"` under `autoload-dev.psr-4`.

   ```sh
   vendor/bin/phpverify generate-tests
   vendor/bin/phpunit tests/Contract
   ```

### Exit statuses

| Status | `verify` | `generate-tests` | `generate-tests --check` |
| --- | --- | --- | --- |
| 0 | Every selected contract is verified. | Every test file is as generated, or retained. | Every test file is confirmed to be current. |
| 1 | A contract is disproved, and nothing is unknown. | A file is edited, not generated, undecided or obsolete. | As before, or a file is missing, outdated or retained. |
| 2 | Something is unknown, a problem occurred, or nothing annotated was found. | A problem made the run incomplete. | A problem made the run incomplete. |

Invalid arguments, an invalid configuration and a Z3 that cannot be started or fails a trivial query always give 2. So does a Z3 that fails on some query of the run, for example because it is killed or runs out of memory; the first failure is reported as a problem, and `generate-tests` then writes nothing. A query that Z3 answers with `unknown`, or not within the time limit, is no failure. `generate-tests` does not fail for a declaration that is not verified; `verify` does.

### Composer scripts

PHPVerify needs no continuous integration. To run everything with one command, add scripts to `composer.json`:

```json
{
    "scripts": {
        "contracts": "phpverify verify",
        "contracts:tests": "phpverify generate-tests --check",
        "check": ["@contracts", "@contracts:tests", "phpunit"]
    }
}
```

`composer check` stops at the first step that fails: a contract that is not verified, a generated test that is not current, or a failing test. Each step can also be run alone.

### Adopting contracts step by step

Start with one directory of small decisions, such as prices, limits and permissions, and add others as they gain contracts. Code without contracts is not reported. A run over chosen paths is faster, but contracts and classes it does not select are unknown to it, so use the configured paths for the final result. Methods of a class are verified on the assumption that only analysed code changes its private properties: review code outside the selection that uses `array_walk()`, `ArrayObject`, callables in variables or bound closures on such objects.

When a method is unknown for a state its objects never reach, such as a negative total, state what holds of every object with `#[Invariant]`. The report marks such values as possibly never reached.

### Existing applications

Code need not be modern to contain contracts. Namespaces, Composer autoloading, `declare(strict_types=1)` and one class per file are not required: PHPVerify reads the files it is given and never runs or autoloads them. Global functions and classes, several in one file, and files with top-level code, templates or any extension are read alike. Write names in contracts and attributes as for global code, `#[\PHPVerify\Ensures(...)]`.

- **Only declarations with contracts are verified**, so untyped and unsupported code beside them is neither reported nor in the way. Parameters and results without a native type may be any value, since PHP does not enforce PHPDoc: test their type before using them (see [Values of several types](#values-of-several-types)).
- **Name single files** to verify single functions and classes: `phpverify verify includes/prices.inc`. Include the files of the classes and functions they use. In an application without Composer, a `phpverify.json` in its top directory marks what belongs to it.
- **A dispatcher such as `$handler($request)` costs trust in objects**, not in functions of numbers and strings: the message of a method that relied on it names the file and line. Exclude such files after checking that they do not change private state [from anywhere](#objects), or call what they dispatch by name.
- **`unserialize()`, `eval`, hydration and reflection cost it too.** Pass `['allowed_classes' => false]` where only arrays and scalars are restored, and keep hydrators and containers out of the run.
- **Code PHP no longer parses** is a problem that makes the exit status 2, and other files are verified nevertheless. Exclude it until it is replaced.

### Writing useful contracts

- **State the exact result** where you can, as `$result === ...`. A bound such as `$result >= 0` is satisfied by many wrong implementations and determines no generated test.
- **Do not restate types** or properties that hold for every implementation. `#[Ensures('true')]` is verified and says nothing.
- **Do not narrow `#[Requires]` only to obtain `verified`.** Every caller must establish it. If an input can occur, describe what happens for it.
- **State what holds after an exception** with `#[Throws(..., ensures: '...')]`, including what stays unchanged.
- **Write the contract from the requirement**, not from the code. A contract copied from the implementation repeats its mistakes.
- **Review changes of contracts and exclusions like code.** A weaker postcondition, a stronger precondition or a new `exclude` can turn a failure into a success.
- **A declaration without generated tests** often has a contract that leaves its result open; the report gives the reason.

## Contracts

```php
use PHPVerify\Requires;
use PHPVerify\Ensures;

#[Requires('$stock >= 0 && $quantity > 0')]
#[Ensures('$result >= 0 && $result <= $stock')]
#[Ensures('($quantity <= $stock && $result === $stock - $quantity) || ($quantity > $stock && $result === $stock)')]
function reserve(int $stock, int $quantity): int
{
    if ($quantity <= $stock) {
        return $stock - $quantity;
    }

    return $stock;
}
```

Installed as a development dependency, the executable is available at `vendor/bin/phpverify` (see [Running](#running)). Use syntactically and semantically valid PHP source (run PHP lint first). Only annotated declarations are checked. Preconditions are assumptions about already-typed arguments; a call from another annotated declaration of the analysed files must establish them (see [Function calls](#function-calls)). Contract strings use PHP expression syntax with mathematical integer arithmetic and `$result` representing the return value.

## Running

```sh
vendor/bin/phpverify verify [--config=FILE] [--exclude=PATH]... [--format=text|json] [--] [<file-or-directory>...]
```

`vendor/bin/phpverify help` lists the commands, `vendor/bin/phpverify help verify` or `verify --help` the options, examples and exit statuses of one, and `--version` the installed version.

Named files are read whatever their extension; directories are searched for `.php` files in name order, without following links. An exclusion names a file or directory, whose contents are then excluded too; `*` and `?` match within one path segment. A path starting with `-` follows `--`.

**Configuration.** `phpverify.json` in the current directory, or the file named by `--config`, sets the defaults for every way of running PHPVerify. Its paths are relative to the file itself:

```json
{
    "paths": ["src", "app/Domain"],
    "exclude": ["src/Legacy", "src/*/Generated"]
}
```

Paths given on the command line replace the configured ones; `--exclude` adds to the configured exclusions. Unknown keys are errors. `tests` places [generated tests](#generated-tests), and `acceptAssumptions` accepts what a [search of the project](#functions-and-subclasses-of-the-whole-project) leaves open. `cache` names a [directory for the answers of the solver](#large-projects). The solver is chosen by the `PHPVERIFY_Z3` environment variable only.

**Reports.** The text report writes one line per annotated declaration (`file:line name [status] message`), with the line of an unsupported statement or failed operation where one is known. Where the analysis stops at an unsupported construct, a second line lists the others of the declaration. Problems go to the error output, and the last line has the numbers of each. `--format=json` writes one document, also when the run fails or, for the standalone command, the arguments are invalid:

| Field | Contents |
| --- | --- |
| `version` | `1`; raised when a field is removed or changes meaning. New fields may be added. |
| `status`, `exitCode` | Outcome of the run: `verified` 0, `disproved` 1, `unknown` 2. |
| `summary` | Number of `files`, `declarations`, `verified`, `disproved` and `unknown`. |
| `results` | For each declaration: `file`, `line`, `declaration` (`Class::method` or function), `class`, `name`, `status`, `message`, `causeLine`, `counterexample`, `counterexampleKind`, `inputs` and `assumedUndeclared`, the functions it assumes [no other code declares](#functions-and-subclasses-of-the-whole-project), empty unless the project accepts assumptions; `obstacles`, the `line` and `message` of further unsupported constructs. |
| `problems` | `file` (or `null`) and `message` of whatever could not be read, parsed or configured. |
| `objectsCreatedAt`, `objectsChangedAt` | Places of the code for which some result does not [assume objects well-formed](#objects). Messages name the nearest three. |
| `classesExtendedIn` | Files that are not analysed and whose classes [may extend one of the source](#calls), for which some result is unknown. Messages name the first. |

**Counterexamples.** Where the solver finds values for which a proof fails, the report shows them as PHP values, and `inputs` holds them by variable or property. They have one of two meanings:

- `reachable`, printed as `Counterexample:`: the declaration can be called with these values, and the failure then happens. An object is written as the calls that build it, as in `$this = new Page(3)->admit(3)`.
- `symbolic`, printed as `Not excluded by the proof, and possibly never reached:`: the values satisfy everything the analysis knows, but a loop or call is only known by its contract, or an object may never get into this state. The declaration is **unknown**, and the values show what an invariant or a stronger postcondition has to exclude.

For a declaration that fails only for the state of supplied objects, the commands search the objects that its class can really build, with the limits described under [Object states](#generated-tests) and smaller ones for the time; where none of these fails, constructor arguments giving a failing state are searched for. If its contract is violated for one of them, it is **disproved**. Finding none proves nothing.

A declaration whose contract is certainly violated for some input is also **disproved** when other inputs fail an operation, as an overflow does. The counterexample is then one for the contract; the operation is reported once the contract holds.

See [Exit statuses](#exit-statuses). An excluded, unreadable or unparsable file never counts as verified: declarations that need it become unknown.

### Large projects

Every selected file is read, since code anywhere may change the objects a contract is about, but only the syntax trees of files that a declaration with a contract may depend on stay in memory: those that declare something named in it, in what this names in turn, or in subclasses, and those with destructors, which may run in any function. Selecting code without contracts costs time, about a second for 1,000 files, and little memory.

A run that reaches PHP's `memory_limit` or `max_execution_time` ends with a problem and exit status 2, in the JSON report too. PHP does not check the limit while it splits a file into tokens, and kills the process without a report at twice the limit. The commands therefore estimate first what this takes, up to 160 bytes for each token, and change no setting. A selected file that does not fit ends the run with a problem that names it; other files are then searched by their text.

Most time is spent in the solver. `"cache": "var/phpverify"` in `phpverify.json` keeps its answers in this directory, so that a run asks only what a change of the code, of the contracts or of a dependency makes new; `generate-tests --check` after `generate-tests` asks nothing again. An answer is used only for exactly the same query, Z3 version and time limit, and undecided queries are always asked again. An answer that is incomplete, damaged or belongs to another query is asked for again, and several runs may use the directory at once. Proofs rest on these answers, and whoever can write to the directory can forge one: do not commit the directory, and restore it in continuous integration only from runs that you trust as much as the code. It can be deleted at any time and is not cleaned up.

### Several files

All selected files are verified as one project: contracts, constructors and methods declared in one file can be used in another. Each file is parsed on its own, so its namespace, imports and `strict_types` apply to it alone, and no application code is executed or autoloaded. See [`examples/shop`](examples/shop/src) for DTOs, a pricing service and order state transitions spread over files.

- Callees are verified before their callers across files. Recursion through several files gives **unknown**, as within one file.
- A function or class declared in more than one selected file, conditionally or not, is ambiguous: its own contract is checked, but no use of it is resolved.
- PHP takes an unqualified call in a namespace for the function of that namespace if it is declared, and for the global one otherwise. The call is resolved to a function its own file declares at top level, and to the global one if the whole project declares none of that name in the namespace, not even conditionally or inside another function. Otherwise it gives **unknown**: write `\min()` or import the function with `use function` if you do not want the result to depend on other files. See [Functions of the whole project](#functions-and-subclasses-of-the-whole-project).
- A name no selected file declares, such as a class of a dependency, gives **unknown**.

The result assumes that the declarations found are the ones the application loads: other files must not declare the same names, and names given by `class_alias()` are not resolved, although [what extends a class under such a name](#functions-and-subclasses-of-the-whole-project) counts. Results are reported per file through `SourceVerifier::verifyProject()`; `SourceVerifier::verify()` still analyses one source on its own. Both know nothing about other code, so unqualified calls of functions the source does not declare are unknown to them; `SourceVerifier::verifiedProject()` takes what is known as `ProjectEvidenceData`, which `ProjectEvidenceFinder` collects. Memory grows with the project (40 to 75 MB for 2,000 small files, depending on their contents), so very large selections may need a higher `memory_limit`.

### Functions and subclasses of the whole project

Whether `min($a, $b)` in the namespace `App` is PHP's `min()` depends on every file that may declare `App\min()`, also on those a run does not select. Likewise, whether a class has further subclasses depends on every file that may extend it (see [Inheritance](#inheritance)). The commands therefore search the project for functions in the namespaces of the selected files and for classes that extend theirs. They read the files and run none of them.

- **The project** is the nearest directory with a `composer.json`, from the working directory upwards, or else the directory of the configuration file. All its files are searched whatever their extension, also excluded ones, installed packages and what `composer.json` loads from elsewhere. Links are followed; `.git` directories are left out. Selecting one file is therefore enough: the others need not be selected or be supported.
- **A function found** makes the call unknown, and the message names the file. Every name in a file counts, whatever it stands for, if the file is longer than 1 MiB, is valid only for another version of PHP, or has short opening tags (`<?`) outside its PHP code, which start code or are text depending on the setting `short_open_tag`. Such a file also makes calls unknown if it only calls the function.
- **A file that PHP cannot load** declares nothing, since PHP parses a file before it runs any of it: examples in documentation, templates of code generators or archives that contain an opening tag by chance. This is decided by the PHP that runs the verifier and by a parser for the newest supported version, with and without short tags; both must reject the file. Where a short tag stands outside code, the parser alone decides, so that the setting of the PHP that runs the verifier has no influence. The same holds for selected files.
- **A subclass found** matters only for what it may change. The search reads which methods the subclass, its traits and all that extend it declare, and which properties their code names. A method that none of them declares is not overridden, and state that none of them names is changed by the analysed code only; that state stays known although the class is not `final`. A subclass counts as changing every property it inherits and can access if it computes the name of a property or uses `include`, `eval` or a loop by reference, and as changing private ones too if it has `__get()`, `__set()`, `__isset()`, `__unset()` or `__destruct()` or calls a function such as `array_walk()`. One counts as changing everything if its file is longer than 1 MiB. A file may extend every class if it does not fit into the memory or has a short tag after code inside a string, as in `"{$f(function () { ?><? })}"`, and no syntax error before it. If several files hinder a result, it names the first and counts the others; the JSON report lists all under `classesExtendedIn`. A trait that nothing declares may be any trait of the project.
- **Another name.** `class_alias()` allows a class to be extended under a name that does not show it, and PHP can be made to call it in ways that no search recognises. The search therefore looks at the subclasses instead. If neither the project nor PHP declares the parent a class names, and no call such as `class_alias('App\Order', 'Order')` shows what the name means, that class may extend every selected class that is not `final`. It cannot if one of its methods has the attribute `#[\Override]` and neither the selected class nor a possible subclass between them has that method: PHP does not load such a class, whatever its parent is called. The attribute tells nothing where the class implements an interface or uses a trait, or where the selected class uses a trait, has a parent that is not selected, or is abstract and implements an interface. Aliases alone, such as Laravel's facades and those of Mockery, make nothing unknown. Applications usually contain some classes with such a parent: parts of installed packages for other packages that are not installed. They concern only what they declare, as described above. With `#[\Override]` on the methods that such a class takes from its parent, a package avoids this for its users. `acceptAssumptions` does not change this.
- **A search with a gap** makes such calls unknown too, and the message names the gap: no project directory, a selected file outside it, a file that cannot be read, or packages that are not installed.

Where a gap cannot be closed, as in an application whose code lies in several places, the project can accept it in `phpverify.json`:

```json
{
    "paths": ["src"],
    "acceptAssumptions": true
}
```

Functions the search did not find are then assumed not to be declared. The text report names them in the line `Assumed that no code outside the analysed files declares: App\min().` before the last one, and `assumedUndeclared` in the JSON reports lists them for each declaration, also those that the contracts, constructors and methods it relies on assume. This applies to the whole project and changes nothing else: a function that was found, or a selected file that cannot be read, still gives unknown.

Functions declared by code run with `eval`, by files the application generates later or loads from outside the project without naming them in `composer.json`, inside archives other than `.phar` files, in files that PHP reads in another encoding through `zend.multibyte`, or by extensions are not found. The same holds for classes: a subclass declared in such a way, also one between a class and another subclass, is not known.

### Generated tests

```sh
vendor/bin/phpverify generate-tests [--check] [--overwrite=FILE]... [--config=FILE] [--exclude=PATH]... [--format=text|json] [--] [<file-or-directory>...]
```

`generate-tests` verifies the selected files and writes ordinary PHPUnit tests with data providers for the verified declarations. `phpverify.json` names where they go; the namespace of the source is repeated below both:

```json
{
    "paths": ["src"],
    "tests": {"path": "tests/Contract", "namespace": "Tests\\Contract"}
}
```

**The tests sample verified contracts; they are not a proof.** A proof covers every input of the supported model, the tests call the real code with a few. They show that the running program agrees with its contracts, and fail when a later change breaks one of the sampled outcomes. Inputs are chosen from the paths of the symbolic analysis, which abstracts calls and loops, so they claim no coverage of runtime paths.

**Inputs** are chosen in a fixed order. First comes one for each outcome where one is found: each symbolic path that throws, and each that returns, divided by the outcomes of `match`, ternaries and logical operators, by every case of a returned enum, by `true` and `false`, and by `null`. Next, every operand of a condition with `&&`, `||` or a ternary on parameters and object state gets an input with which it alone decides the condition, where one is found: `if (!$this->empty && $size > $this->free)` is tested with a large size for an empty object and with a fitting one for an object that is not. Then come values at the edges of the comparisons that decide between outcomes, also against the present state of an object, as in `$size > $this->capacity - $this->bytes`. Where the state of an object is what decides, such an edge is also tested with the state that decides the other way. Last are boundary values of one parameter at a time, starting from the inputs of all outcomes in turn (0, 1, -1, the integer limits, empty strings and arrays, `null`, every enum case, and literals of the function and its contracts with their neighbours). Where none of these usual values fits, as for `$x % 1000 === 77`, `\strlen($name) > 100` or a key that must exist in an array, the solver proposes the smallest value that does. Every input satisfies the preconditions. Objects are created only with a public constructor that is itself verified, certainly returns for the chosen arguments and determines the value of every property. A class without such a constructor is reported; no state is ever fabricated.

**Outcome coverage.** For each outcome the JSON report states under `outcomes` whether a test has it (`covered`), no input can have it (`unreachable`, which the solver has shown) or none was found (`unresolved`). The text report notes outcomes for which no input was found. Where the objects there are allow no input for an outcome, or for an edge between outcomes, constructor arguments and method calls that lead to a suitable state are searched for, with at most 12 calls. A limit of 7 attempts is therefore reached, one of 9,999 is not: the outcome stays unresolved, and the report says how far the search went. Where the contract of a called function leaves open which outcome an input has, only an input for which no other outcome is possible counts. An operand that decides a condition is listed as an outcome of its own, such as `operand 1 making condition 1 false`; conditions and operands are numbered in the order of the paths. If an input was found for an outcome, but none with which the operand decides alone, that is listed separately, ending in `decided by one operand alone`. Operands take about half of the inputs and solver queries the outcomes leave, and object states are searched for them last; those not tried are unresolved unless another input shows them, and the report notes it. Paths through loops and conditions on the results of calls are not divided further, so this is no coverage of executions.

**Object states.** Further states are reached as an application reaches them: by calling verified public methods whose `#[Modifies]` permits a change of `$this`, such as `new Order()`, then `add($item)`, then `confirm()`. The test makes these calls on the real object before it calls the method under test; a call that fails there fails that test and never counts as the expected exception. Each call must satisfy its preconditions and invariants and is proven to return, and each state is established completely, including which properties hold the same object, before the next call. A sequence for which this fails is not used, and the reason is reported. States with equal values and the same aliasing are used once. Where nothing a test observes would change in any of these states, one in which it does is searched for, as for an outcome: a counter must have reached its warning threshold before a test can tell `reset()` from a method that does nothing.

This exploration is a bounded sample and claims no coverage of the reachable states. By default it makes at most 3 calls, reaches 16 states per class (shared among the sequence lengths) and tries 3 argument lists per method and state, with at most 600 solver queries per declaration for all of them; what was left out is reported. Objects given to constructors and to these calls are used as constructed, without calls of their own, and a state that holds an object created inside a method is not established. All queries for one declaration stop after 60 seconds. These bounds belong to `GenerationLimitsPolicy`; see [Extending](#extending).

**Expected outcomes** are never obtained by running the code or evaluating a contract in PHP. A result is asserted only where the solver shows that the contract *and* every path of the function allow exactly one value for that input; an exception only where no path returns and all throw the same declared class. Whether an input returns or throws follows from the verified paths, not from the contract alone. Otherwise the input is skipped and the reason reported: `$result >= 0` alone, for example, determines no result. An input with an integer beyond 10,000 is also skipped where the function, a function it calls, or a constructor or method that prepares the input has a `while`, `do` or `for` loop, which might otherwise run practically forever. This is a heuristic, not a guarantee: smaller integers can still make nested loops run long. Results of type `int`, `bool`, `string`, enums, arrays of them and `null` are compared with `assertSame()`; other objects are compared by their state.

**State after a call.** After a call that returns, and after the expected exception, the test also compares the state of `$this` and of the parameters `#[Modifies]` permits the call to change, and of the object it returns or creates. It reads that state as any other code can: public properties, also those of objects held by public properties, and public verified methods without parameters that declare neither `#[Modifies]` nor `#[Throws]` and have no `while`, `do` or `for` loop. Where the call was given an object of the same class, the test compares identity too. Where a postcondition leaves a value open but the [transitions](#objects) of the class allow only one, that value is compared. Private state is never exposed. Without any of these a `void` method gets no test for calls that return.

```php
$subject = $subject();
$exception = null;
try {
    $subject->add($item);
} catch (\DomainException $exception) {
}

self::assertInstanceOf(\DomainException::class, $exception);
self::assertSame($state, [
    '$subject->status' => $subject->status,
    '$subject->total()' => $subject->total(),
]);
```

A value is compared only where the solver shows that the *contracts* of the called code allow no other one, together with the state before the call. What the implementation happens to do beyond its contract is not asserted. An exception's contract must therefore state what holds afterwards, such as `#[Throws(\DomainException::class, ensures: '$this->total === \PHPVerify\old($this->total)')]`; otherwise everything the call may change is open. By default at most 10 observations are made for each way a call ends, with at most 900 solver queries per declaration; what a limit left out is reported.

**Files.** Each class gets `<Class>ContractTest`, each function `<Name>FunctionContractTest`. A generated file states its source and carries a checksum, by which the command recognizes its own unedited files:

- Handwritten files and generated files edited since are never changed; `--overwrite=FILE` replaces exactly the named one. The code follows the `laravel` preset of Laravel Pint, which leaves it unchanged; exclude the directory from formatters with other rules, whose changes count as edits.
- Nothing is written when a source cannot be read or parsed.
- Generated files whose declarations are gone or no longer give tests are reported as obsolete, not deleted.
- Tests are not removed only because their outcomes were not established this time: the declaration is no longer verified, or the solver did not decide a query or reached a limit. If nothing else differs, the file is kept and reported as retained. If the update would also change something else, it is reported as undecided and kept until `--overwrite` names it. Retained tests are those of an earlier run and may no longer match the contracts, so `--check` does not accept them as current; running them shows whether the code still agrees.
- `--check` writes nothing and reports what is missing, outdated, undecided, edited, retained or obsolete.

See [Exit statuses](#exit-statuses). `--check` cannot confirm a retained file to be current. A declaration that is not verified gets no tests, which is reported but does not change the exit status; use `verify` to enforce verification. Output is reproducible for the same source and solver. A query the solver does not decide within two seconds is skipped, so another Z3 version or a much slower machine can select other inputs; existing tests are then retained, and `--check` fails until a run decides them. PHPUnit 10 or later must be installed by the project, and the tested code must be autoloadable.

### Laravel

The `phpverify:verify` Artisan command takes the options of the standalone command and uses the same runner, `phpverify.json` and reports. Paths are relative to the application's base directory. The package is not auto-discovered; register it for the environments that need it in `App\Providers\AppServiceProvider`:

```php
use PHPVerify\Bridge\Laravel\PHPVerifyServiceProvider;

public function register(): void
{
    if ($this->app->environment('local', 'testing') && class_exists(PHPVerifyServiceProvider::class)) {
        $this->app->register(PHPVerifyServiceProvider::class);
    }
}
```

```sh
php artisan phpverify:verify app/Domain
php artisan phpverify:generate-tests app/Domain
```

### Symfony

Enable the bundle for development and testing in `config/bundles.php`; the command then works as in Laravel, relative to the project directory:

```php
return [
    // ...
    PHPVerify\Bridge\Symfony\PHPVerifyBundle::class => ['dev' => true, 'test' => true],
];
```

```sh
php bin/console phpverify:verify src/Domain
php bin/console phpverify:generate-tests src/Domain
```

`PHPVERIFY_Z3` must be set in the process environment: Symfony's `.env` files do not set it for `getenv()`.

### Framework compatibility

| Framework | Tested with |
| --- | --- |
| Laravel 12, 13 | PHP 8.3, 8.4 |
| Symfony 6.4, 7.4 | PHP 8.3, 8.4 |
| Symfony 8.2 | PHP 8.4 |

The integrations are optional: the package requires no framework, and the standalone command needs neither an application boot nor a database. Install PHPVerify with `--dev`. With the registrations above, `composer install --no-dev` leaves an application that runs without PHPVerify; annotated code keeps working because PHP does not load attribute classes until they are read by reflection. As with any development bundle, run Symfony with `APP_ENV=prod` in that case.

Frameworks establish no facts: Laravel validation rules and Symfony constraints are not assumed to have been enforced, and framework classes are outside the analysed source. State what a declaration needs with `#[Requires]`, and check it where the data enters.

## Supported subset

Concrete named functions, static methods and instance methods with `int`, `float`, `bool`, `string`, `array`, enum or class parameters and return types, unions of these, `mixed` or no type (see [Values of several types](#values-of-several-types)), optionally nullable (`?int`, `int|null`), or the return type `void`, where classes are declared in the source (see [Objects](#objects)); literals, `null`, `isset()`, `empty()` and `??` of local variables, elements and properties, parameters, integer addition/subtraction/multiplication/negation, integer division and remainder, string literals and interpolation, casts, [floats](#floats), concatenation (`.` and `.=`), string offsets (`$s[$i]`), array literals, element reads, writes, appends and `unset()`, the built-in functions `intdiv()`, `abs()`, `min()`, `max()`, `strlen()`, `str_contains()`, `str_starts_with()`, `str_ends_with()`, `trim()`, `ltrim()`, `rtrim()`, `substr()`, `strpos()`, `implode()`, `in_array()`, `count()`, `array_key_exists()`, `key_exists()`, `array_is_list()` and those for types, floats, strings and arrays named below, comparisons of numbers, strict equality, Boolean negation; `&&`, `||`, `??`, ternaries, `match` and supported loose comparisons `==` and `!=` (see [Conditional evaluation](#conditional-evaluation)); calls of annotated functions, static and instance methods of the analysed files, default parameter values, `new`, property reads and writes; return statements, `unset()` of local variables, if/elseif/else, `switch`, and `while`, `for`, `do`-`while` and `foreach` loops with `break` and `continue`, verified through declared invariants and termination measures (see [Loops](#loops)); `throw` statements and expressions, `try`, `catch` and `finally` (see [Exceptions](#exceptions)). A `void` function has no `$result`, and its call has no value: it only counts as false where a truth value is needed, as in `$x > 0 && save();`. Each reachable arithmetic intermediate must remain in the signed 64-bit integer range. No application code is executed.

Integer division follows PHP exactly where the result is an `int` and is never modelled as a float:

| Operation | Result | Unsafe (gives **unknown**) |
| --- | --- | --- |
| `$a / $b` | the quotient, only when the division is exact | `$b === 0` (`DivisionByZeroError`); inexact division (PHP returns a float); `PHP_INT_MIN / -1` (float) |
| `$a % $b` | remainder with the sign of `$a` (`-7 % 3 === -1`, `7 % -3 === 1`) | `$b === 0` (`DivisionByZeroError`) |
| `intdiv($a, $b)` | quotient rounded toward zero | `$b === 0` (`DivisionByZeroError`); `intdiv(PHP_INT_MIN, -1)` (`ArithmeticError`) |

Built-in functions are recognised when the call resolves to the global function and has plain positional arguments: `\intdiv(...)`, or `intdiv(...)` where no function of the namespace and no `use function` import takes its place (see [Functions of the whole project](#functions-and-subclasses-of-the-whole-project)). The same holds in contracts. `abs($a)` takes one `int` and is unsafe for `PHP_INT_MIN` (PHP returns a float); `min()` and `max()` take two or more `int` arguments. Contracts use mathematical integers, so a division there is undefined only for a zero divisor or, with `/`, an inexact quotient. Division by a symbolic divisor is non-linear arithmetic; the solver may then answer unknown.

Local variables are supported through assignments (`$total = $a + $b;`), compound assignments (`+=`, `-=`, `*=`, `/=`, `%=`) and increment/decrement (`++$x`, `$x++`, `--$x`, `$x--`), as statements or inside expressions and conditions (`$y = $x++;`, `return ($x *= 2) + 1;`, `if (++$x > 3)`, `$a = $b = 0;`), including reassignment of locals and parameters. A prefix operator yields the new value and a postfix operator the previous one. A compound assignment or increment computes its new value with the same operator as the plain expression (`$x *= 2` as `$x * 2`, `$x++` as `$x + 1`), so the same overflow and division rules apply: incrementing `PHP_INT_MAX` gives **unknown**, because PHP turns the variable into a float, even when only the previous value of `$x++` is used. Only variables holding numbers can be incremented or compound-assigned. Each execution path keeps its own variable values, so an assignment inside one branch never affects a sibling branch. Assigned values are checked for overflow at the assignment, even when the variable is never used afterwards. Contracts always refer to the **original** parameter values; `$result` in a contract is always the return value, even if the body has a local named `$result`; locals cannot be referenced from contracts.

Updates are applied in PHP's evaluation order, but PHP fetches a plain variable operand only when its operator runs, so `$x + $x++` and `($x + 0) + $x++` differ. An expression is therefore supported only when each variable it updates appears nowhere else in it except inside that update's own right-hand side (`$x += $x` is supported; `$x + $x++`, `$x = $x++` and `$y = ($x = 1) + $x` give **unknown**). A conditional expression completes the operands that decide before it evaluates an outcome, so `($y = $x) > 0 && $y < 5` is supported. An update inside a construct whose rule does not declare how that operand is evaluated gives **unknown**. Property reads, unlike plain variables, happen when their operand is evaluated: in `$a->balance + $a->reset()` and `f($a->balance, $a->reset())` the balance is read before the call, and the analysis keeps the value read then. The offsets of an assigned element are evaluated before the assigned expression, the object whose property is assigned after it, as in PHP.

### Floats

A `float` is a 64-bit binary floating-point number with PHP's rounding, infinities, `-0.0` and `NAN`, never an exact decimal or real number: `0.1 + 0.2 === 0.3` is disproved, and so is `$a === $a` for a `float $a`, which may be `NAN`. Supported are literals, `+`, `-`, `*`, negation, comparisons, `<=>`, also with an `int`, which PHP converts to the nearest float, truthiness, `floor()`, `ceil()`, `sqrt()`, `abs()`, `is_nan()`, `is_infinite()`, `is_finite()`, the constants `PHP_FLOAT_EPSILON`, `PHP_FLOAT_MAX`, `PHP_FLOAT_MIN`, `INF`, `NAN` and `M_PI`, and passing an `int` where a `float` is declared. A cast to `int` drops the fraction and is safe only for a finite number in the range of `int`. A condition, `!`, `&&`, `||`, `empty()`, `(bool)` or a case of `switch (true)` is safe only for a float that is not `NAN`, since PHP 8.5 warns about it; the result is the same on older versions, so that a proof does not depend on the version. Exclude `NAN` with a precondition or a test such as `!is_nan($f) && $f`.

`round($x)` is exact except for numbers of 10^15 and more and those within a relative distance of 10^-14 from a half, where versions of PHP differ. `round($x, 2)` is only known to have the sign of the number and, for numbers of usual size, to stay between the integers around it; `number_format()` is only known not to be empty. A claim that needs more gives **unknown**, never disproved.

**Unknown**: converting a float to a string, whose digits are not modelled; `%` and `**` of floats, `min()` and `max()` of floats; division of two ints with a remainder; and comparing arrays that may hold floats, since PHP compares an array with itself without looking at a `NAN` in it. Proofs about several float operations are hard for the solver and often end as **unknown** within the timeout; statements about single operations, comparisons and constants are usually decided.

### Values of several types

A value declared with a union (`int|string`, `int|false`), `mixed`, `array` without PHPDoc or no type at all may be any value of these types, objects and resources included. It can be returned, stored, passed to such a parameter, compared with `===` and `!==`, tested by `is_null()`, `is_bool()`, `is_int()`, `is_float()`, `is_string()`, `is_array()`, `is_object()` and `is_scalar()`, and used as any value where all its types allow the operation, as in `(bool) $x` for scalars.

Everything else needs a **test before it** that leaves only suitable types, on the same path and without a change of the variable in between: `is_int($x) ? $x + 1 : 0`, a guard clause such as `if (!is_string($x)) { return ''; }`, or `$x === false ? -1 : $x` for `int|false`. Without one the result is **unknown** and the message names the type to exclude (`Expected Int, got string. The value is of type int|string: test before that it is not string.`). Tests of elements work alike: `is_int($row['id'] ?? null) ? $row['id'] : 0`.

**PHPDoc is not trusted about values without a native type**: `@param int $x` on an untyped parameter changes nothing, since PHP does not check it. PHPDoc of an `array` describes its elements and is checked like a precondition where analysed code calls the function (see [Arrays](#arrays)). A function without a return type returns `mixed`, and `null` where it ends without `return`. An untyped property starts as `null`.

Casts and `intval()`, `floatval()`, `strval()` and `boolval()` follow PHP for `null`, booleans, numbers and strings. The number a **string** starts with is left open: equal strings convert equally, and a proof holds whatever the number is, but a violation that depends on it is **unknown**, not disproved. `instanceof` is not supported, and casts of objects neither.

### Class constants

`C::LIMIT`, `self::LIMIT` and constants of interfaces are supported in code, contracts and defaults when their value is certain: the class is declared once in the analysed source, and the constant is an expression of literals, supported operators and other such constants or enum cases. A constant takes its name from the class that declares it, a parent or an interface, and private and protected ones are only visible where PHP allows them. Contracts name classes as the code around them does: by imported names, names of the namespace, `self` or fully qualified names. Callers evaluate a contract with the names of the file it is written in. `static` and `parent` are rejected there.

An array constant may hold values of several types, and its elements can be read and tested: `isset(self::RATES[$code]) ? self::RATES[$code] : 0`. Tables of a few hundred entries are usual cases. An element under a literal key has the type of its own value, others may have the type of any. Of PHP's own constants, `PHP_INT_MAX`, `PHP_INT_MIN`, `PHP_INT_SIZE` and those of [floats](#floats) are supported; in a namespace write `\PHP_INT_MAX`, since the namespace may declare one of that name.

**Unknown**: `static::LIMIT`, `$object::LIMIT`, constants of classes outside the selected files, those that depend on themselves, use other global constants, `new` or calls.

### Null and nullable types

A nullable parameter or return type (`?int`, `?bool`, `int|null`) admits `null` and the values of its inner type. `null` can be assigned, returned and compared: `$x === null`, `$x !== null`, and `$x === 5` for a nullable `$x`, are compared exactly, and a function declaring `?int` may return an `int` or `null`, as can a callee receiving them. A possibly null value used where `int` or `bool` is required, as in `$x + 1`, gives **unknown** (`Expected Int, got ?Int.`), since PHP would convert `null` instead of failing; a test that excludes `null` makes the value usable as non-null where it holds: after `if ($x === null) { return 0; }`, inside `if ($x !== null)`, and in the later operands of `$x !== null && $x > 3`, `$x === null || $x > 3`, a ternary or `match (true)`. Assigning the variable again ends this. Values of different types are never identical, so `$x === true` is false for an `int`. A variable's type must stay the same throughout a loop, so a variable holding `null` before a loop that assigns it an `int` gives **unknown**.

### Conditional evaluation

`&&`, `||`, `$a ?? $b`, `$condition ? $a : $b`, `$value ?: $fallback`, `match` and `throw` expressions follow PHP: operands are evaluated in order, each at most once, and an operand PHP skips produces no effect, exception, precondition, safety condition or read of an undefined variable. Operands may contain assignments and calls, and each branch then continues on a path of its own; without effects the whole expression becomes one term.

- **Conditions** of these operators may have any supported type and are tested by PHP's truthiness (`0`, `""`, `"0"`, `null` and `[]` are false). So are those of `if`, `!` and loops. Whether an object of a class not known is true is **unknown**, since classes of PHP extensions may decide it.
- **Types:** without effects, the value has a type accepting all outcomes: that of one of them, its nullable variant (`$x > 0 ? $x : null` is `?int`) or a [union](#values-of-several-types). A nullable value that `??` or `?:` selects has its non-null type.
- **`match`** compares by `===`. Without a `default` arm, a value that no condition equals throws `\UnhandledMatchError`, which must be caught, permitted by `#[Throws]` or impossible: an exhaustive `match` needs no `default`. In contracts, a `match` needs a `default` arm.
- **`throw`** in an expression behaves as the statement and gives no value: `$x ?? throw new Missing()`.
- **`switch`** compares by `==`, evaluates case conditions in order until one equals the subject, and enters `default` only when none does, wherever it is written. Cases fall through. `break` and `continue` both leave the `switch`, which counts as a level: `continue 2` continues the loop around it.

Loose comparison is supported where PHP's result needs no conversion between numbers and strings:

| Operands of `==` | Compared |
| --- | --- |
| `int` and `int` | by value |
| `bool` and any type with a truth value | by truth |
| `null` and `int`, `null`, array or object | equal when the other value is falsy |
| `null` and `string` | equal only to `""` |
| `string` and a literal that is not a numeric string | as `===` |
| a nullable operand | `null` and the inner type separately |

Everything else gives **unknown** (`Unsupported loose comparison of Int and String.`), including two strings that may both be numeric. So do an update of a variable used elsewhere among the operands that decide, such as a `match` or `switch` subject changed by a condition; `??=`; and a property assignment inside a larger expression.

### Presence tests: `isset()`, `empty()` and `??`

`isset($x, ...)`, `empty($x)` and `$x ?? $default` are supported for statically named local variables, array elements and declared properties, and `??` also for any other supported left operand. They read a variable only where its initialization is established: a definitely initialized variable is tested for `null` (and, for `empty()`, falsiness: `0`, `false` or `null`), and a definitely uninitialized one (never assigned, or `unset()`) is absent. A potentially initialized variable, such as one assigned inside a loop and tested after it or in a later iteration, gives **unknown** (`Cannot establish whether $y is initialized.`). The right operand of `??` is evaluated only where the left value is absent or `null`, so it needs to be safe only there; see [Conditional evaluation](#conditional-evaluation) for effects in it and the type of the result. A property is absent where its object is `null` or absent and where it is not initialized: `$this->next->total ?? 0` needs no test of `$this->next`, and after `isset($this->next)` the property can be used as non-null. In contracts, only parameters and `$result` are initialized; testing any other name gives **unknown**. PHP evaluates every offset of a tested element, even where its container does not exist, so the offsets must be safe: `isset($missing[intdiv(1, $x)])` needs `$x !== 0`. `isset()` with several arguments stops at the first one that is not set, so an argument's offsets need to be safe only where the earlier arguments are set. An element of a nullable array that is `null` is not set.

### Strings

A PHP string is a sequence of bytes, and is modelled as one: lengths and offsets count bytes, so `strlen("é")` is 2 in UTF-8 source and `"é"[0]` is `"\xc3"`; no character encoding is assumed. Supported are literals (escape sequences as PHP decodes them), interpolation (`"{$code}-$n"`) as concatenation, `string` and `?string` parameters and returns, `===` and `!==`, concatenation with PHP's conversions of operands (an `int` to its decimal digits with a leading `-` when negative, `true` to `"1"`, `false` and `null` to `""`), `.=`, `strlen()`, `str_contains()`, `str_starts_with()` and `str_ends_with()`, `trim()`, `ltrim()` and `rtrim()` with their default characters, `substr()`, `strpos()` with two arguments, `implode()` with a separator, `strtolower()` and `strtoupper()`, which change only the letters `a` to `z`, `is_numeric()`, `empty()` (`""` and `"0"` are falsy) and reads `$s[$i]` with an `int` offset, negative offsets counting from the end. A read outside the string, which PHP answers with a warning and `""`, is an unsafe operation, so it gives **unknown** unless the offset is proved within bounds. The model assumes every string is shorter than `PHP_INT_MAX` bytes, as memory limits ensure. String comparison with `<`, `>`, `<=` and `>=`, loose comparison, offset writes, numeric strings used as numbers or offsets, `mb_*` and other string functions give **unknown**.

Of some functions only the possible results are known, so that code can call them and test what they return. `preg_match($pattern, $text)`, with a literal pattern that PHP accepts, gives 1, 0 or `false`; groups, a third argument, are not supported. `time()`, `date()` and `strtotime()` give another value at each call, `strtotime()` also `false`; contracts cannot call them. What depends on more gives **unknown**.

### Arrays

A PHP array is an ordered map, and is modelled as one, not as a list: each array has its keys in insertion order, a value per key and PHP's next free element. Keys follow PHP's conversion: an `int` key stays an `int`, a string that is a canonical decimal `int` within the 64-bit range (`"7"`, `"-3"`, but not `"07"`, `"-0"`, `"+1"`, `" 1"` or `"9223372036854775808"`) becomes that `int`, and any other string stays a string; `bool`, `null` and other offsets give **unknown**. Writing an existing key replaces its value in place, a new key is appended at the end, and `$a[] = $v` uses the next free element: one more than the largest `int` key ever inserted, or `0` before any, never reusing keys freed by `unset()` (PHP 8.3). An append when that key is taken, as after `PHP_INT_MAX`, is unsafe and gives **unknown**. `unset($a[$k])` removes an entry and keeps the order of the others. Arrays are values: assigning an array copies it.

Supported are array literals with optional keys (`[1, 2]`, `["a" => 1, 5 => 2]`, duplicate keys replacing earlier ones), element reads `$a[$k]`, nested reads and writes (`$a[0][] = 9`), writes, compound assignments and increments of elements, appends, `unset()` of direct elements (the offset is evaluated first; unsetting an element of `null` has no effect, of an undefined variable makes PHP warn and is reported as a read of an undefined variable, and of a potentially initialized variable gives **unknown**), `isset()`, `empty()` and `??` of elements at any depth, `===` and `!==` (same keys in the same order with identical values), `empty()` of arrays, `count()`, `array_key_exists()`, `key_exists()`, `array_is_list()`, `array_keys()` and `array_values()` with one argument, and `in_array()` with `true` as third argument. Writing an element of an undefined or `null` variable creates the array, as PHP does. A read of a key that may be missing, which PHP answers with a warning and `null`, is unsafe, so it gives **unknown** unless the key is proved present; so does a write below a missing element. Elements may be of different types (`['id' => 1, 'name' => 'x']`): those written under literal keys keep their own type, and others are [values of several types](#values-of-several-types), also after a write under a key that is not a literal, a loop or `unset()`. These give **unknown**: references, spreads, list destructuring outside `foreach`, `foreach` by reference, array functions other than those above, and array-to-string conversion.

PHPDoc gives the elements of a native `array` or `?array` (`@param list<int> $items`, `@return array<string, int>`); without it they may be anything. The restricted PHPDoc language supports `int`, `float`, `bool`, `string`, `mixed`, `array`, unions, `T[]`, `array{id: int, name?: string}`, `int|string` and its synonym `array-key`, `?T`, `T|null`, `list<T>`, `non-empty-list<T>`, `array<T>`, `array<K, T>` and `non-empty-array<K, T>` with `K` one of `int`, `string`, `int|string` and `array-key`; a type outside this language says nothing, so the elements may be anything. An array shape admits no other keys, and `?` marks one that may be missing. `int|string` and `array-key` declare any `int` or string value, not a stored key: an element declared `int|string` may be `"5"`, which is not identical to `5`, `"0"` is falsy, and used as an offset the value goes through PHP's key conversion, so `"5"` addresses the key `5`. `list`, `non-empty` and key types are refinements, not types, since operations can break them: a parameter's refinements are assumed by the function and become part of the precondition callers must establish, and a `@return` declaration's refinements become part of the postcondition, checked on every return and assumed by callers. Element refinements, as in `list<list<int>>`, are neither assumed nor checked. A statement's `@var` declares the type of the variable it assigns, as in `/** @var list<int> $out */ $out = [];`, so that a variable starting as `[]` can receive elements in a loop; only the type is used, refinements are neither assumed nor checked, and a value the type does not accept gives **unknown**. In contracts, write `\count()`, `\array_key_exists()` and `\array_is_list()`; element reads there must be well-defined, so `$result[0]` needs `\count($result) > 0` or a refinement implying it.

The reserved contract function `\PHPVerify\nextKey($array)` gives the key `$array[] = ...` would use, computed by the same append semantics as the program: PHP's next free element, or 0 before any `int` key. It names this candidate key only and does not guarantee that an append succeeds: when the key is taken, as after `PHP_INT_MAX`, the append is unsafe. A loop that changes an array only by `$out[] = ...` keeps a list a list without saying so. A list keeps no record of the key, and `unset()` leaves it above the count, so a loop that changes the array in other ways states what it keeps: `@invariant \array_is_list($out) && \PHPVerify\nextKey($out) === \count($out)`. Like `\PHPVerify\position()`, it exists only in contracts.

An array that reaches analysed code must not hold PHP references, at any depth. PHP keeps them when it copies the array, so after `$row = [&$total]`, writing an element of a copy also changes `$total` and every other copy, which the model does not follow. Verified declarations cannot make such an array, since every construct creating a reference gives **unknown**; code outside them, such as an old function filling an array by reference, must not pass one on.

### Function calls

A call is verified **modularly**, through the callee's contract, never by inlining its body. It is supported when it certainly invokes a declaration of the analysed files:

- a top-level function, called by its fully qualified name, by an imported name, or by an unqualified name that certainly denotes it (see [Several files](#several-files));
- a static method declared in a top-level class, called as `ClassName::method()` or `self::method()`; a `private` or `protected` method only from the same class;
- an instance method of a class of the source, called on a receiver of that declared type, or on the parent with `parent::` (see [Inheritance](#inheritance)).

The callee must be annotated and **verified** in the same run; its contract is never trusted otherwise. `SourceVerifier` verifies callees before their callers, and each declaration once. Arguments are evaluated left to right; there must be one for every parameter without a default and none beyond the parameters, each must have the parameter's type (no coercion), and named, unpacked or by-reference arguments are unsupported. At the call:

1. the callee's preconditions, with the arguments substituted, must hold (otherwise `Cannot establish callee precondition.`);
2. the result is a fresh value of the callee's return type about which only the callee's postconditions are known.

**Default values.** An omitted argument takes the parameter's default, to which the callee's preconditions apply as to any argument. A default is an expression of literals and supported operators, such as `-5`, `60 * 60`, `'a' . 'b'` or `[1, 2]`, evaluated with the semantics of program code; property defaults follow the same rule. Class constants are supported as described below. The declaration gives **unknown** when a default uses a global constant, `new` or a call, may overflow or fail, or has another type, including `null` for a type not declared nullable. A default before a required parameter is never used, as in PHP. A declaration is verified for every value its precondition allows, not only for its defaults.

Each call is a separate abstraction, so `f($x) === f($x)` holds only if `f`'s postconditions determine the result. Because the abstraction may admit results the callee never returns, a postcondition that does not follow from the callee contracts gives **unknown** (`Postconditions do not follow from the callee contracts.`), never disproved. Calls may appear wherever updates may, including nested calls (`f(g($x))`), assignments, conditions and as statements (`check($x);`). Each call spends one exploration step, and instantiated contracts are subject to the same expression limits as the caller.

Unsupported calls give **unknown**: unknown, unannotated, unverified or ambiguously declared callees; recursion, direct or mutual (callees on a call cycle are never verified first); calls inside contracts other than of [queries](#queries-in-contracts); dynamic and `static::` calls, instance calls that code outside the analysed source may override (see [Inheritance](#inheritance)), first-class callables, and callees with variadic or by-reference parameters.

Reading a variable that has no value on some reachable path produces **unknown** with a counterexample. Incrementing or compound-assigning such a variable reads it. A read on a path that the precondition and earlier conditions make unreachable is accepted. A read inside a short-circuited operand counts as reached.

Not supported (always **unknown**): reference assignment (`=&`), compound assignments whose operator is unsupported (`**=`, bitwise and shift assignments), `list()`/`[...]` destructuring other than by `foreach`, superglobals, order-dependent updates as described above, `global` and `static` variables.

Unsupported syntax, reachable overflow, uninitialized reads or fallthrough, contracts that may be undefined, inconsistent preconditions, exploration or expression-size limits and undecidable solver queries produce **unknown**, never verified. The message names the property that could not be established. A counterexample is expressed using solver variables prefixed with `v_`. Exit statuses are listed under [Running](#running).

### Loops

A loop is verified through its **invariant** and **measure** (variant), declared in a doc comment directly before the loop. Neither is inferred.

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

Each `@invariant` is a Boolean expression and several are conjoined; at most one `@variant`, an `int` expression. An annotation runs to the next tag, across lines; other text and tags are ignored, and a non-doc comment (`/* … */`) declares nothing. Annotations use contract semantics (mathematical integers, `\intdiv(...)`, no updates or calls), but refer to the **current** values of parameters and locals at the loop head; a variable read there must have a value on every path reaching it.

The invariant must hold at the loop head: before each evaluation of the condition for `while` and `for` (after the `for` initializers), and before each execution of the body for `do`-`while`. The loop is analysed once, from an arbitrary head state:

1. **Initialization:** the invariant holds on entry (`Cannot establish loop invariant initialization.`).
2. **Arbitrary iteration:** every variable the loop may change, as the handlers of its condition, step and body declare (including nested loops), gets a fresh value of the same type within the integer range, constrained only by the invariant. Variables it does not change keep their values, and an array it only appends to with `$a[] = ...` stays a list if it was one and does not get shorter.
3. **Preservation:** every path back to the head preserves the invariant (`Cannot establish loop invariant preservation.`). Paths back are the end of the body and each `continue`, followed by the `for` step, or by the `do`-`while` condition when it holds.
4. **Termination:** on every such path the measure was non-negative at the head and is strictly smaller now (`Cannot establish termination.`). Without `@variant`, every reachable path back gives this result; a loop that no reachable path re-enters, because every iteration breaks or returns, needs no measure. `break` and `return` need no decrease.
5. **Exit:** after the loop the invariant holds together with the failed condition, including changes the condition made (`while ($i++ < $n)` leaves `$i` incremented), or the state at a `break`.

On every path back to the head each variable that had a value there must still have one (`Unsupported loop: $x changes from Int to no value in an iteration.`). If its type differs, the loop is analysed again with a type for both, such as `?int` for `$last = null` before a loop that assigns an `int`, or `list<string>` for `$out = []`; a type that still grows after a few attempts, as with `$a = [$a]`, gives **unknown**. Later code must exclude the types it cannot use, as everywhere, and every variable not declared modified must keep its exact value (`… changes without being declared modified …`). A variable first assigned inside the loop has no value at the head, so it cannot be read where the loop is left from the head; it keeps its value on the paths that leave the loop after assigning it: at a `break`, through a `while` or `for` condition that assigns it, or from a `do`-`while` body before its condition. Assign it before the loop to use it at the head. Since the abstraction may admit states the loop never reaches, a postcondition that does not follow from the invariants gives **unknown** (`Postconditions do not follow from the loop invariants.`), never disproved. A `for` condition list evaluates each expression and the last one decides; an empty condition always holds.

`break N` and `continue N` take a positive integer literal no greater than the number of enclosing loops and `switch` statements; `continue 2` returns to the outer loop's head and is checked against its invariant and measure. Other levels give **unknown**.

#### `foreach`

`foreach ($array as $value)` and `foreach ($array as $key => $value)` iterate by value over an array, with distinct local variables as targets. As in PHP, the array is evaluated once and the loop iterates over that copy in insertion order: changing or reassigning the variable inside the body changes neither the entries visited nor their number. The invariant holds before each entry is visited; the reserved contract function `\PHPVerify\position()` gives the number of entries already visited there, from 0 up to the count, and refers to the innermost `foreach`. Array keys do not measure progress, since they need not be 0, 1, … in order.

```php
/** @param list<int> $prices */
#[Requires('\count($prices) <= 1000')]
#[Ensures('$result === \count($prices)')]
function countAll(array $prices): int
{
    $n = 0;
    /** @invariant $n === \PHPVerify\position() */
    foreach ($prices as $price) {
        $n++;
    }

    return $n;
}
```

A `foreach` terminates without `@variant`: the entries not yet visited decrease. A declared measure is checked instead. The value variable has the array's element type; the key variable has the type `array-key`, an `int` or a string as PHP stores keys, so `$key === 7` and `$key === "x"` are compared exactly (the key `"7"` is the `int` 7), `$array[$key]` and `"" . $key` work, keys can be stored in an array declared `list<int|string>` or `list<array-key>` (`@var`), where they keep their `int` or string value, and arithmetic on a key gives **unknown**. After the loop the key and value variables are potentially initialized unless they had a value before it. `foreach ($rows as [$id, 'name' => $name])` is written as PHP allows, with keys or without and with nested and skipped elements, for local variables and literal keys; each element must be proved to exist, for example by the shape `list<array{int, string}>`. `\PHPVerify\position()` is reserved for `foreach` invariants: elsewhere in contracts, and anywhere in program code, it gives **unknown**. `foreach` over other values, by reference, with a list that assigns to anything but distinct local variables or with the same variable as key and value gives **unknown**.

Not supported (always **unknown**): `goto`, inferred invariants or measures, lexicographic or other non-integer measures, and loops in functions verified without loop contracts.

### Enums

```php
enum Status: string
{
    case Draft = 'draft';
    case Paid = 'paid';

    #[Ensures('$result === ($this === \Shop\Status::Paid)')]
    public function isFinal(): bool
    {
        return match ($this) {
            self::Draft => false,
            self::Paid => true,
        };
    }
}
```

Unit and backed enums declared in the source are types of their own with exactly the declared cases; they are neither objects with state nor integers. They are supported as parameters, return values, properties and array elements (`list<\Shop\Status>`), also nullable and across files. Supported are cases, `===` and `!==`, `match` (exhaustive without `default` when it names every case), `->name`, `->value`, `cases()` in declaration order, `from()`, which throws `ValueError` for a value of no case, `tryFrom()`, which returns `null` for it, and static and instance methods with contracts, including those of implemented [interfaces](#interfaces).

In PHPDoc, write enum names fully qualified; `self` and `static` are rejected there. Contracts can also use imported names and `self`. A counterexample shows a case as its position in the declaration, starting at 0.

Always **unknown**: enums using traits, `Status::class`, comparisons with `<` or loosely with Booleans, comparing an enum with a scalar or values of two different nullable enum types, `$status?->value`, `isset($status->value)`, `from()` in contracts, and arguments of `from()` and `tryFrom()` that are not of the backing type.

### Exceptions

A function that may end by throwing declares each permitted exception class with `#[Throws]`:

```php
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

#[Requires('$quantity > 0')]
#[Ensures('$result === ($quantity <= $stock)')]
function available(int $stock, int $quantity): bool
{
    try {
        take($stock, $quantity);
    } catch (InsufficientStock) {
        return false;
    }

    return true;
}
```

**Contracts.** `#[Ensures]` describes normal returns only. `#[Throws(X::class, ensures: '...')]` permits exceptions of `X` and its subclasses, and its optional condition describes the state in which they leave the function: it may use the parameters, `$this` and `\PHPVerify\old()`, but not `$result`, nor `$this` in a constructor. The attribute is repeatable and declarations may overlap: an exception is permitted when any declaration matches it, and the conditions of **every** matching declaration must hold. An exception that no declaration permits gives **unknown** (`Cannot establish exception coverage.`). At least one `#[Ensures]` is still required; a function that never returns can declare `#[Ensures('false')]`.

**Callers.** After a call, a caller considers the normal return and each declared exception. An outcome whose condition contradicts what is known of the arguments is ruled out. An uncaught exception must be permitted by the caller's own contract.

**Object state.** An exception undoes nothing: every change made before it remains, must lie within the `#[Modifies]` frame, and `$this` must satisfy its class invariants when the exception leaves a method. When a constructor throws, no object is created, while its changes to existing objects remain. A method implementing an interface method may throw only what the interface contract permits, under the interface's conditions.

**Supported classes.** PHP's common exceptions and errors with the standard constructor (`Exception`, `Error`, `TypeError`, `ValueError`, `ArithmeticError`, `JsonException` and the SPL exceptions, among others), and classes of the source with an empty body that extend one of them. They are created with up to three positional arguments: a string message, an `int` code and a previous exception, none of which is modelled; only the class is. A caught exception can be thrown again or passed as the previous one.

**Handlers.** `try` supports several `catch` clauses, several classes in one clause, nesting, rethrowing and `finally`. Clauses are tried in order; where only a parent class is known, as after a call, each clause that may match is explored, and a class ruled out by one clause stays ruled out in later and outer ones. A `finally` block runs on every path, including `return`, `break` and `continue`; a returned value is fixed before it runs, while changes it makes to objects remain, and a return or exception inside it replaces the pending one.

**Runtime errors are not catchable here.** An operation that may fail, such as a division by zero, an overflow or an unmet precondition, stays an unproved obligation and gives **unknown** even inside a `try` that would catch PHP's error, as do unsupported operations and undecided solver queries.

Not supported (always **unknown**): exceptions that declare members or implement interfaces, exception classes not listed above or not declared in the source, `getMessage()` and other reads of an exception, `instanceof`, comparing exceptions or storing them in arrays or properties, and exceptions as parameters or return values.

### Objects

Classes declared in the analysed source can be created, read, changed and passed around. They need not be `final`: what a class that may be extended supports is described under [Inheritance](#inheritance). Objects of a class that, itself or in a parent or subclass, uses traits, declares property hooks (on ordinary or constructor-promoted properties), the magic methods `__get`, `__set`, `__isset` or `__unset` or a destructor, has a property of an unsupported type or is declared more than once give **unknown** as parameters, results and property values; the methods of such a class can still be verified where they do not depend on this. Interfaces declared in the source can be implemented (see [Interfaces](#interfaces)), but interface types give **unknown**.

```php
#[Invariant('$this->balance >= 0')]
final class Account
{
    #[Requires('$balance >= 0')]
    #[Ensures('$this->balance === $balance')]
    public function __construct(private int $balance) {}

    #[Requires('$amount > 0 && $amount <= 1000000 && $this->balance <= 1000000')]
    #[Modifies('$this->balance')]
    #[Ensures('$this->balance === \PHPVerify\old($this->balance) + $amount && $result === $this->balance')]
    public function deposit(int $amount): int
    {
        $this->balance = $this->balance + $amount;

        return $this->balance;
    }
}
```

Both methods verify. `deposit()` may read `$this->balance` in its precondition only because the constructor, and every method writing the property, is verified with a contract, which makes `Account` trusted (see the trust boundary below); without the constructor contract it gives **unknown**.

**Model.** An object is identified by a reference into a symbolic heap, never copied as a value. Assigning, passing or returning an object copies the reference, so every variable naming the same object sees each change, and two object parameters may name the same object unless a precondition says otherwise. Each property has a value and, separately, an initialization state: reading an uninitialized typed property gives **unknown**. `new` allocates a reference distinct from every existing object, including parameters and objects reachable through their properties. Typed properties, nullable object references (`?Account`), promoted constructor properties, property assignments, compound assignments (`+=`, `.=`, `??=` and others) and increments of properties, `readonly`, visibility and `$this` are supported; property types follow the parameter types listed under [Supported subset](#supported-subset), plus classes of the source.

**Trust boundary.** Objects are assumed to be created through their constructor and changed only through the analysed code: whatever code outside the analysed source does except calling constructors and methods with their preconditions satisfied lies outside the model. That includes files it includes, objects restored from sessions and caches, which are taken to be as they were stored, and extensions that write memory, such as FFI. Destructors of classes outside the analysed source are assumed not to throw and not to call analysed code. Outside code must also not supply analysed code with the name of a function, class or method, a fetch mode or a reflection object listed below. Within that boundary, a function may assume that an object it receives is well formed — its private, protected and readonly properties are initialized and satisfy their declared refinements and invariants — only when its class is *trusted*: every method that may write its properties is verified with a contract, and so is its constructor. This includes the methods of parents and of all classes that share a protected property, and the constructors of subclasses. A class without a constructor, inherited or its own, is checked as if it had an empty one: its objects are created from the defaults of its properties, which must all have one and must satisfy the refinements and invariants. A constructor that is declared, even an empty one, needs a contract. A method may write properties when it assigns, increments, unsets or references one, returns or yields one by reference, passes one to a call, iterates by reference, contains a closure, `eval`, `include` or `require`, whose code the analysis cannot see, or contains code of the first two kinds below; such a method without a verified contract leaves the class untrusted. Results that rely on a class that turns out not to be trusted, or on a contract that is no longer verified, are revoked to **unknown** after all declarations are verified. A public mutable property can be unset or reassigned by unseen code, so reading it from an object the function did not create gives **unknown**; a violation that depends on the state of a supplied object is reported as **unknown**, not disproved, since that state may be unreachable.

**Code that writes private state from anywhere.** Some facilities of PHP change private properties from any code or create objects without their constructor. A class is not trusted while the analysed code, inside or outside classes, may use one on its objects. The message names every place. It counts as such a use to

- call `array_walk()`, `array_walk_recursive()` or `mb_convert_variables()`, or name one in a string;
- make PHP call a callable the source does not name, with a possible object: `$f($object)`, `$object |> $f`, `\call_user_func($f, $object)`, or a callback of `array_map()`, `array_filter()`, `array_reduce()`, `usort()`, `uasort()`, `array_udiff()`, `array_find()`, `iterator_apply()`, `CallbackFilterIterator`, `Fiber` and the others in `CallbackTable`. The callable may be one of the functions above, or a method such as `exchangeArray()`;
- give an object to an `ArrayObject`, `ArrayIterator` or `RecursiveArrayIterator`, whose elements then are the properties of the object: by creating one, by `exchangeArray()`, or by calling its constructor or `__unserialize()` again. Extending one of these classes and naming one in a string or with `::class` count too, as do `__invoke()` and a computed class or method name with a possible object, `new $class($object)` or `$o->$method($object)`, except for methods of `$this`;
- use reflection to write a property, or to call or create something with a possible object: `setValue()`, `setRawValue()`, `invoke()`, `invokeArgs()`, `newInstance()` and `newInstanceArgs()`. Of these, names that other classes use too count only if the analysed code mentions reflection or contains `new $class`; then every computed call counts, even without an object;
- create objects without their constructor by reflection: `newInstanceWithoutConstructor()` and lazy objects;
- restore objects with `unserialize()`, `igbinary_unserialize()`, `msgpack_unpack()`, `session_decode()` or the method `unserialize()` of another object, unless the option `allowed_classes`, written in place, is `false` or lists only classes outside the analysed code;
- fetch database rows into a class that is analysed or not named: `fetchObject()`, `mysqli_fetch_object()`, `pg_fetch_object()` and the modes `PDO::FETCH_CLASS` and, with a callable that is not written in place, `PDO::FETCH_FUNC`. The same holds for the `classmap` of `SoapClient`. PHP sets the properties before the constructor runs, or without one. The arguments are read as PHP assigns them, also by name. A method of a class of the analysed code that happens to be called `fetchObject()` or `fetchAll()` does not count where the type of the object tells that it is meant;
- run code with `eval`;
- bind a closure with `Closure::bind()`, `bindTo()` or `call()`, if any closure of the analysed code may write a property;
- give a class another name with `class_alias()`, if the call does not name the class as a string or with `::class`, or it is one of PHP's mentioned here.

Creating objects without their constructor, restoring them, fetching them and `eval` concern every class. The other uses need to be given an object, so they concern only classes whose objects can get there: those whose objects *escape*.

**Objects that escape.** An object is kept while every place it is in declares its class, a parent, a subclass or an interface of it as type: parameters, results and properties, besides local variables. It escapes where the analysed code puts it anywhere else, for example

- into an array, a property or parameter without such a type or typed `object` or `mixed`, or a by-reference parameter;
- in the array that a variadic parameter such as `Order ...$orders` holds, where this array is passed on, even to `count()`, returned or stored outside a local variable. Reading its elements with `$orders[0]` or `foreach` keeps them;
- into a function or class the analysed source does not declare, or out of a closure, a generator or a function without such a result type;
- into a variable that is global, bound by reference or read by name, as with `compact()`;
- together with an object that has it in a property and escapes itself.

A class also counts as escaping where the source passes its name on, as `Order::class`, or has it in a string, since the name can create objects; where a method returning such an object is named in a string or made a closure; where a *function* returns one and the source calls something it does not name; and where a call stack from `getTrace()` or `debug_backtrace()` is passed on, returned or stored, or an argument or object is read from it, while counting it and reading the files, lines and function names of its calls do not matter (the same keys inside an argument are those of the application and tell nothing); and where the source calls the methods of reflection that return what a closure holds. An `Order` that is only passed to typed parameters is therefore trusted whatever a middleware elsewhere does with `$next($request)`, and an `Order` in an array is not. The message names the first place.

This relies on the trust boundary: code outside the analysed source must not hand the analysed code such an object in a value whose type does not tell so, as an element of an array or an argument of an untyped parameter, nor the name of its class. The name must also not be put together by the source from pieces that contain neither the whole short name nor the beginning of its namespace.

**Exceptions.** An exception holds the arguments of the calls that ran when it was made, which `(array) $exception`, `array_walk()`, reflection and other code can read. So any object may be taken from an exception that escapes, and every class counts as escaping then. An exception is kept in places that declare its type, as the objects above are, and also where it is

- thrown, or given as the previous one to an exception whose constructor is that of PHP;
- described by a function of PHP such as `get_class()`, `sprintf()` or `error_log()`, or by its own methods such as `getMessage()`.

It escapes where it is given to any other code outside the analysed source, whatever is done with the result: a logger, a facade or a helper may keep it, or call the source back with it. `$this->logger->error($e->getMessage(), ['line' => $e->getLine()])` gives a text and a number and matters to no class; `['exception' => $e]` and `report($e)` give the exception. It also escapes with an object that has it in a property and escapes itself, into an untyped parameter of the source, an `ArrayObject`, a result whose type is an interface the source does not declare, or a handler given to `set_exception_handler()` that does not declare the type of its parameter. Undeclared classes count as exceptions where the source throws or catches them or their name ends with `Exception` or `Error`. Where the source has the name of an exception as a value, even as the key `'error'` of an array, an object made by `new $class` may be one.

**Callables the source does not name.** `$name()` may call `debug_backtrace()`, wherever the value of `$name` comes from. The source shows that it does not where the callable is named or written in place, where it is an object, as a parameter or property of the class declared `\Closure` or as another class, and where the literal parts of a text exclude such functions, as in `"handle_{$type}"`. The result of every other callable is followed like a call stack. It does not matter where it is dropped, compared, printed, converted to a scalar, used by PHP itself, as in `usort()`, or returned as a scalar or class; it does where it is passed on, stored, or returned without such a type. Making a closure of such a callable counts too, as do `invoke()` and computed methods where the source may use reflection. Declare `\Closure` instead of `callable`, or the type of the result, to keep such code from mattering.

None of this matters while the analysed code contains nothing that writes objects it is given. The trust boundary covers only what the source cannot show: code outside it must not hand back, in a value whose type does not tell so, an exception that it made or caught, nor give the source a closure of a function such as `debug_backtrace()`.

These uses do not count:

- `clone $object`, since a copy satisfies whatever the original does. `clone($object, [...])` of PHP 8.5 writes properties: it counts as a write where it stands in a class or closure, and a class with an invariant or refinement and a `public(set) readonly` property is never trusted.
- Reflection that only reads.
- Callables the source names: literal strings, `strlen(...)`, `[$this, 'compare']`, `$this->compare(...)` and closures written in place, also in a local variable that is only assigned such values, compared and called.
- Calls with literals only. Numbers, casts to `int`, `float` or `bool`, literal strings and arrays of these are literals; a string that is computed or cast is not, since it may name `call_user_func()`, which calls the next argument.
- A call with exactly one positional argument of a by-value parameter declared `\Closure` that is only called and compared, as `$next($request)` in a middleware or `\array_map($callback, $this->items)`, unless analysed code makes a closure of a callable it does not name, as `$g(...)` or `\Closure::fromCallable($g)` do. The functions above need two arguments.
- Callbacks that receive only keys or strings, as those of `uksort()` and `preg_replace_callback()`.
- For a wrapper named in the code, a literal array, an `(array)` cast and a property of `$this` declared `array`, so `new \ArrayIterator($this->items)` over such a property does not matter. A `RecursiveArrayIterator`, which also holds the objects among its elements, and `__unserialize()` always count.

Declare the types of parameters, results and properties that hold the object, declare a callback as `\Closure` where one value is passed to it, use `foreach` and generators, or [keep such code out of the run](#existing-applications); then it is code outside the analysed source, which must leave these objects alone.

**Destructors.** A destructor may run wherever the last reference to an object goes. In a function that works with modelled objects and has a value that may be any object, such as an untyped parameter, one matters only if it may change what is proved: if it, or what it calls, writes a property of the name of one of these objects, may throw, or calls code that the analysed source does not declare. In a function that catches exceptions every destructor that is not empty matters, since an error in it may be caught. A method that a class outside the analysed files may override counts as such code too. The message names the destructor and its effect.

**Property visibility.** Reading and writing a property are decided separately. A write needs the property's set visibility: the one declared with PHP 8.4's `private(set)`, `protected(set)` or `public(set)`, otherwise its ordinary visibility, which `readonly` narrows to `protected(set)`. A `readonly` property can therefore be initialized only from within its class, even on a new object, unless it is declared `public(set)`. A write PHP would reject gives **unknown**. A `readonly` or `private(set)` reference protects only the reference: the object it names can still change through its own accessible properties. Asymmetric visibility is parsed only when the parser targets PHP 8.4 or later, as the default one does when it runs there.

**Constructors.** A constructor runs with a fresh `$this`, whose properties have their defaults, must initialize every typed property without a default and must establish the class's invariants before it returns. Within it, `readonly` properties may be assigned once. `new C(...)` requires access to the constructor — a private or protected constructor only from within its class, as through a static factory — checks the constructor's preconditions, and afterwards the object satisfies its postconditions and invariants.

**Methods and calls.** Instance methods (`$object->method(...)`) and static methods are bound through the declared class of the receiver, which must be non-null, and [may be overridden](#inheritance); private methods are callable only from their class, protected ones also from related classes. As for functions, the callee is used only through its verified contract. `#[Modifies]` lists the objects (`'$account'`) or properties (`'$this->balance'`) a method or function may change; targets are resolved with the identities the parameters have on entry. **Without `#[Modifies]`, a declaration may change no object that existed when it was called**; objects it creates itself are exempt. Every property write is checked against the frame, even through another variable naming the same object, and a caller keeps everything outside the callee's frame unchanged. In postconditions, `\PHPVerify\old(expression)` evaluates its argument in the state on entry. A call with an empty frame that returns no object or array leaves the heap unchanged.

**`self`.** In the parameter, return and property types of a class, nullable ones included, and in `new self(...)`, `self` is the class whose declaration contains it, as PHP binds it, and is supported wherever that class is. It is not supported in interfaces, traits and anonymous classes, nor in PHPDoc types and contracts, where the class name must be written out. `static` and `parent` are not supported as types.

**Loops.** A loop that writes properties, calls methods with frames or creates objects gives every property of every class the function may use a fresh value at the loop head, constrained only to keep the values and initialization of objects outside the enclosing frame, to keep initialized `readonly` values, and to keep initialized properties initialized. A loop invariant must restate whatever later code needs about changed properties. Single objects are not reset individually.

Class invariants and transitions need no restating where PHPVerify can carry them through the loop itself:

- An object whose class is trusted and which satisfied its class invariants where the loop is entered satisfies them at every iteration, and array properties keep their PHPDoc refinements, as long as the loop does not reassign the variable. `$this` is excepted where the loop itself writes a property its invariants or transitions read.
- If the function is not verified that way, it is analysed once more with further conditions: the class invariants of `$this` where the loop writes such a property, those of the objects in variables the loop reassigns, and the transitions of `$this` since entry. They are assumed at the loop head only because that analysis must also prove them on entry and at the end of every iteration. Its result counts only when it verifies the function; otherwise the message is that of the first analysis. Such a function can take twice as long.

An object that is meant to violate its invariant at the loop head, such as one that an outer loop repairs after an inner loop, is not covered where other objects or loops of the function need these conditions; restate what holds in the invariants of the loops. An object already broken where the loop is entered is never assumed repaired.

**Invariants.** `#[Invariant('...')]` on a class states a condition over private, protected or readonly properties of `$this` that hold no objects; it may use operators and built-in functions, but no other variables, calls or `\PHPVerify\old()`. Invariants follow a *visible-state* discipline:

- constructors establish them; every method must re-establish them for `$this` at each return and when an exception leaves it, and a function returning an object for that object;
- before a call or `new`, the objects passed must satisfy their invariants, which then hold for them and for the result after it;
- on entry, a function assumes them of its receiver and object parameters only when their class is trusted;
- objects read from properties are never assumed to satisfy them, and properties an invariant reads can be written only through `$this`.

While a method has broken its own invariant, calling another method on `$this` gives **unknown**.

**Transitions.** An invariant describes one state; `#[Transition('...')]` on a class describes which changes of state are permitted, by relating `\PHPVerify\old()` of a property to the resulting state. The attribute is repeatable and every transition must hold:

```php
enum Status { case Draft; case Paid; case Shipped; }

#[Transition('\PHPVerify\old($this->status) !== \Status::Shipped || $this->status === \Status::Shipped')]
#[Transition('$this->total >= \PHPVerify\old($this->total)')]
final class Order
{
    // ...
}
```

- A transition covers **one method call**, from its entry to its return or to the exception leaving it, not the whole history of the object. Where each step may add one, a method making two steps does not satisfy `$this->n <= \PHPVerify\old($this->n) + 1`.
- Every instance method must establish it for `$this` at each reachable exit, whether it is public, protected or private and whether or not it changes anything: a transition that requires a change rejects methods that only read. The states in between are not restricted.
- **Private helpers are held to it too.** A helper that leaves a forbidden state gives **unknown** even if every method calling it would restore a permitted one; move such a step into the calling method.
- A nested call is checked on its own, and its caller for the complete effect.
- A constructor is exempt for the object it creates, which has no previous state, but not for others.
- A method never assumes the transition it has to prove. A caller may rely on it for the receiver of a call, also where the call throws, once the called method is verified. It is not known of other objects the call was given, which may have been changed by several calls.

A transition may read what an invariant may read, and must read a property both inside and outside `\PHPVerify\old()`. Those properties can be written only through `$this`: a write through a parameter, an alias or another object of the class, as in a static method or a constructor, gives **unknown**. A transition that is not established gives **unknown** and is named (`Cannot establish class transition: $this->total >= \PHPVerify\old($this->total) at a return.`), as does one that may be undefined or that the solver cannot decide. In a class with transitions, a method without a contract is reported as **unknown** when it may break one: an instance method that may write properties or calls other code, any other instance method where the transitions are not known to permit a call that changes nothing, and a static method or constructor that may write an existing object, put one into an `ArrayObject` or run its constructor again. A transition declared on an enum, on a method or on an interface of the source is not supported: the methods with contracts it concerns give **unknown**.

Two examples combine invariants, transitions and queries. [`examples/order-workflow.php`](examples/order-workflow.php) fixes the total of an order once it is confirmed and keeps shipped and cancelled orders as they are. [`examples/ui-state.php`](examples/ui-state.php) models the state behind a search screen: an answer to an earlier search is ignored, and the selection always names an existing result. It describes state only; PHPVerify knows nothing about rendering, events or concurrency.

What transitions do not show: a rule that is always true, such as `$this->n >= \PHPVerify\old($this->n) || true`, restricts nothing and is not reported; a method with no reachable exit establishes every rule; and code without contracts outside the class is not checked, nor are writes outside the [trust boundary](#objects).

#### Inheritance

A method is verified for every object it may be called on, also for objects of subclasses. What code outside the analysed files may extend decides what can be known:

- **Every subclass is known** when the class is `final`, or when the search finds no other class that may extend it. The commands [search the project](#functions-and-subclasses-of-the-whole-project), including installed packages, and name the file of the first one found. The class and its known subclasses can then be used as parameters, results and property values, and its methods can be called on any of these.
- **A subclass outside the analysed files that changes nothing relevant** leaves this as it is: one that neither names an inherited property nor overrides the method that is called. If it has a constructor of its own, a constructor of the class that is not `final` establishes nothing about private properties without a default.
- **Otherwise** the methods of the class are still verified. They can use their parameters, the constants and static methods of the class, its own `private` properties and its `private` or `final` methods, since no subclass can replace these. A constructor that a subclass may replace establishes nothing about private properties, unless each has a default or the constructor is `final`. Public and protected properties give **unknown**: a subclass may declare hooks for them. So do calls of methods that a subclass may override. The same holds when the class extends a class or uses a trait that the source does not declare.

```php
class Invoice // may be extended by code the analysis does not see
{
    #[Requires('$net >= 0 && $paid >= 0')]
    #[Ensures('$result === ($net > $paid ? $net - $paid : 0)')]
    private function due(int $net, int $paid): int // verified
    {
        return $net > $paid ? $net - $paid : 0;
    }
}
```

**State.** An object has the properties of its class and of all parents. A private property belongs to the class that declares it: a subclass may declare another one of the same name, and cannot read the one of its parent. A redeclared public or protected property is the same property, with the default of the subclass; redeclaring a `readonly` property gives **unknown**. Contracts name the properties that the class of the object can name, whatever class the contract is written in.

**Overriding.** A call uses the contract of the method in the declared class of the receiver. An overriding method must therefore honour the contracts of the methods it overrides, by the rules for [interfaces](#interfaces), and every known one must be verified, or the call gives **unknown**. An abstract method needs a contract but is not verified itself. `parent::method()` calls the method of the parent and nothing else.

**Constructors.** `parent::__construct(...)` is supported in a constructor as long as the properties of the parent still have their defaults; it needs a verified contract like any call. Afterwards the postconditions of the parent constructor are known, and the invariants of the parent hold. A class without a constructor of its own is checked as if it had one that passes its arguments on.

**Invariants and transitions** hold for the objects of all subclasses, whose methods are checked against them. They may name the properties the class itself declares, and `readonly` ones of its parents: a parent does not know the rules of its subclasses.

#### Interfaces

A class may implement interfaces declared in the source, including through interfaces they extend. Each method implementing an interface method with a contract must honour that contract, with the interface's parameters bound by position:

- it must accept every call the interface preconditions allow — it may require less, never more;
- it may change only what the interface `#[Modifies]` allows;
- at every return reached under the interface preconditions it must establish the interface postconditions — it may ensure more, never less;
- under the interface preconditions it may throw only exceptions the interface permits, with the conditions declared there.

Parameter types must be exactly the interface's, and a parameter with a default in the interface needs one in the implementation, of any value; the return type may be narrower, as `int` for `?int`. An incompatible implementation gives **unknown** (`Cannot establish contract compatibility …` or `Cannot establish contract compatibility.`). Interface methods are not verified on their own and are reported as **unknown**. Since calls through an interface type could reach implementations outside the analysed source, interface types themselves remain unsupported and no closed world is assumed: calls are verified only through a class. The contract of an interface that no selected file declares at top level is not known, so its implementations are checked against their own contracts only; select the interface's file together with them.

Not supported (always **unknown**): objects of classes with traits, property hooks, magic accessor methods or destructors, interface types, `static::` and dynamic calls, `clone`, `instanceof`, element writes to properties (`$this->items[] = ...`), freshness in contracts (identity such as `$a !== $b` is supported), invariants and transitions over nested objects, and objects in loops that need per-object reasoning.

### Queries in contracts

A contract may call an instance method that only computes a value, so that it need not repeat what the method means:

```php
#[Invariant('$this->balance >= 0')]
final class Account
{
    #[Requires('$balance >= 0')]
    #[Ensures('$this->balance === $balance')]
    public function __construct(private int $balance) {}

    #[Ensures('$result === $this->balance')]
    public function balance(): int
    {
        return $this->balance;
    }

    #[Requires('$amount > 0')]
    #[Ensures('$result === ($this->balance() >= $amount)')]
    public function covers(int $amount): bool
    {
        return $this->balance >= $amount;
    }

    #[Requires('$amount > 0 && $this->covers($amount)')]
    #[Modifies('$this->balance')]
    #[Ensures('$this->balance() === \PHPVerify\old($this->balance()) - $amount')]
    public function withdraw(int $amount): void
    {
        $this->balance = $this->balance - $amount;
    }
}
```

The method must belong to a supported final class or enum, be **verified** in the same run, declare neither `#[Modifies]` nor `#[Throws]`, return a scalar, an enum or a nullable one of these, and have a postcondition of exactly the form `$result === expression`, whose right side does not name `$result`. Further postconditions are permitted. The call then stands for that expression, with the arguments in place of the parameters; the method is never run.

- **State.** A query reads the state the surrounding expression reads: the resulting one in a postcondition, the one on entry inside `\PHPVerify\old()` and in `#[Requires]`. An object created after entry has no state inside `\PHPVerify\old()`.
- **Definedness.** The contract calling the query must itself establish that the receiver is not null, that the arguments lie in the range of their types, that the query's precondition holds, and that the receiver and any objects passed satisfy their class invariants. Otherwise the result is **unknown** (`Cannot establish contract well-definedness.`). In loops, the class invariant is available as described under [Objects](#objects).
- **Access.** A contract may call the methods its own declaration may call. A public method's contract may use a private query, and callers from outside may still rely on it. The contract of an interface method may call only public methods of the class implementing it.
- **Cycles.** A query that is needed to verify itself, directly or through others, is not verified. In particular, a query that relies on properties being initialized or on an invariant needs the verified constructor of its class, so the contract of that constructor cannot call it: write the property there, as above. If a query turns out to be unverified, every result that used it is unknown.

Queries may be used in `#[Requires]`, `#[Ensures]`, `#[Throws]` and loop annotations. Not supported (always **unknown**): calls of functions, static methods and constructors in contracts, queries in `#[Invariant]` and `#[Transition]`, queries returning objects or arrays, `?->`, first-class callables, named or unpacked arguments, and calls that are never evaluated because a literal decides the condition before them, as in `true || $this->covers(1)`. This also concerns `$result || $this->covers(1)` where a path returns the literal `true`: write the query first, or read the property instead.

## Limits

Exploration is bounded to 2048 steps across all paths, where each statement execution, each assignment, compound assignment or increment, each call, and each branch of a conditional expression with effects spends one step, as does each exception a call may throw and each empty `catch` body it reaches (a `finally` block is explored once per path entering it; a loop body is explored once per path reaching the loop, so nested loops multiply; finding the variables a loop changes visits each statement once per analysis and scans each expression within the node limit); to 4096 syntax nodes per statement or contract expression; to 8192 queries replaced in the contracts one function uses, nested at most 32 deep; and to 64 KiB per compiled expression (its term plus its safety condition, checked for every sub-expression of program code and contracts). Deeply branching, self-amplifying, very long or long-chained expressions therefore produce **unknown**; so do long sequences of writes to large nested arrays, whose terms grow with each write. What one function accumulates across all paths (path conditions, obligations, object state and instantiated contracts) is bounded to 16 MiB, checked before each term is built; beyond it the result is **unknown** (`Accumulated symbolic size limit exceeded.`). Analyses within the default limits stay below PHP's default `memory_limit` of 128 MB in the measured worst cases. A loop that changes object state adds one quantified condition per property of every class the function may use, so its cost grows with the number of those classes and properties. Queries about arrays involve quantifiers over positions, so the solver may answer unknown for satisfiable ones, notably for string values of `int|string` array parameters. No analysis of loops other than those described under [Loops](#loops), calls other than those described under [Function calls](#function-calls), arrays other than those described under [Arrays](#arrays), objects other than those described under [Objects](#objects), references, database state, side effects or framework internals. A verified result applies only to the specified properties, typed inputs and supported model; it does not establish requirements correctness or compiler/runtime correctness. This initial implementation requires independent validation before production use.

## Development

### Structure

Class names end with their role (`…Rule`, `…Handler`, `…Data`, `…Enum`, `…Policy`, `…Interface`, `…Exception`), and each role has its own folder:

| Path | Contents |
| --- | --- |
| `src/` | Public entry points: `SourceVerifier`, `FunctionVerifier`, `VerificationResult`, `VerificationStatus`, the `Requires`, `Ensures`, `Throws`, `Modifies`, `Invariant` and `Transition` attributes. |
| `src/Project/` | The files of a project: `SourceReader` parses one, `SourceSummarizer` lists what other files may need to know of it, and `ProjectSource` keeps the syntax trees that contracts may depend on, while `TreeCache` bounds the others and `MemoryBudget` refuses files too large for the memory there is. `DeclarationIndex` combines the kept files, `DeclaredClasses` reads every file once for the names in its class heads, and `SubclassIndex` finds with it which classes may extend others and what they declare. Results of a project. |
| `src/Runner/` | `VerificationRunner` and `GenerationRunner`, which every entry point uses: configuration, source discovery, generated files (`TestFileStore`), limits of PHP (`ResourceGuard`), and the reports in `Report/`. `StandaloneApplication` is the `phpverify` executable with its help. |
| `src/Generation/` | Test generation without PHPUnit: `TestPlanner`, inputs (`InputGenerator`, `InputSelection`, `WitnessFinder`, `ValueProposer`, `ObjectBuilder`), object states (`StateEstablisher`, `SequenceExplorer`, `StateSearcher`), what is observed after a call (`StateProber`), their `Value/`s and established outcomes (`Expectation/`). `PhpUnit/` renders the plans. |
| `src/Bridge/` | Optional console commands shared by the Laravel service provider and the Symfony bundle. |
| `src/Analysis/Heap/` | The symbolic heap (`HeapScope`), modification frames (`FrameResolver`), loop heap effects, class trust and the scanners finding code that may change any object: `InvocationReader` tells which callables code makes PHP call, `CallbackTable` which functions of PHP call one. `ForeignWriteScanner` in `src/Verification/` combines them. |
| `src/Analysis/Escape/` | `EscapeAnalysis`, which tells whether objects of a class can be in values whose type does not say so: `ObjectFlow` follows them through the code, `ClassFamily` knows the names they are declared by, `SourceCode` indexes the source once. `ForeignWrites` in `src/Verification/` asks it which classes the code found above concerns. |
| `src/Analysis/Compiler/` | `ExpressionCompiler`, `ExpressionRuleInterface` and `EvaluationOrderInterface`; `EvaluationContext`, the conditions under which the compiled code runs; `Rule/` holds one rule per expression kind, `Builtin/` the built-in functions and their registry. |
| `src/Analysis/Call/` | `CallResolverInterface`, through which the analysis obtains callee contracts, and `QueryResolverInterface`, through which contracts obtain the values of queries. |
| `src/Analysis/Loop/` | `LoopContractResolverInterface`, through which the analysis obtains loop invariants and measures, and the optional `LoopObjectResolverInterface` for class invariants and transitions in loops. |
| `src/Analysis/Execution/` | `ExecutionEngine`, `ControlFlowExecutor`, `SideEffectEvaluator`, `PropertyWriter`, `ProofObligationCollector`, and the handler and context interfaces; `Handler/` holds one handler per statement kind, `Completion/` the constructs receiving returns, exceptions, breaks and continues, `Loop/` the iteration checks. |
| `src/Analysis/Semantics/` | Integer semantics, bounded for program code and mathematical for contracts; floats, conversions between types (`Conversion`) and which values PHP tests without a warning (`TruthTest`). |
| `src/Analysis/Value/` | Concrete PHP values (`ValueInterface`) and `ModelReader`, which reads them from the answers of the solver. |
| `src/Analysis/Policy/` | Overridable defaults: integer range, analysis limits, which variables count as locals, which function or static method a call certainly invokes. |
| `src/Analysis/{Data,Enum,Exception,Smt}/` | Immutable values, enums, analysis exceptions, and building (`SmtBuilder`) and reading (`SmtTerm`) SMT-LIB terms. |
| `src/Contract/` | Reading signatures and contract attributes, with `Data/`, `Enum/` and `Policy/` subfolders. |
| `src/Verification/` | The parts `FunctionVerifier` combines: contract clauses, object state (`AnalysisHeaps`), constructors, what holds at every exit (`ExitObligations`), checking the collected proof obligations, results and counterexamples (`ResultWriter`); the declarations of a source, verified results, class trust and the contract-based call resolver. |
| `src/Solver/` | The solver interface, the Z3 integration, and what remembers answers: `MemoizingSolver` during a run, `AnswerStore` between runs. |

### Extending

Defaults are methods, not constants, and every collaborator is passed into its constructor, so behaviour can be changed without editing the package:

- **New statement:** implement `StatementHandlerInterface` and add it by overriding `ExecutionEngine::defaultHandlers()`, or pass a handler list to the constructor. Evaluate expressions through the `ExecutionContextInterface`: `evaluations()` applies assignments, increments, calls and throws and returns the state and value of every path that completes, each of which the handler must continue; `evaluateWithEffects()` does the same for handlers that continue on one path and gives **unknown** when there are several; `conditions()` also tests the value, as `if` and loops do; `evaluate()` accepts only expressions without updates or calls, other than calls a rule compiles directly such as built-in functions, and gives **unknown** for others, checking every node before compiling, so a handler cannot silently drop an update even inside an operand a rule does not compile. A handler continuing one state on several branches reserves the path and condition of each further branch through `size()` before building it, as `IfHandler` and `SwitchHandler` do. Both apply the expression node limit, and both reject expressions with other effects (`print`, `include`/`require`, `eval`, `exit`, `yield`, shell execution, `clone`) wherever they occur, with `Unsupported side-effecting expression`, so no rule can discard them either.
- **Completions:** a handler ending a path sends a `CompletionData` (return, exception, break or continue) to `ExecutionContextInterface::completions()` and returns no state for it. A handler that intercepts completions of nested statements walks them inside `CompletionStack::within()` with a `CompletionFrameInterface`, which returns a completion to pass it outwards or `null` to hold it. A frame that a `break` or `continue` level counts implements `JumpTargetInterface`, as `LoopFrame` and `SwitchFrame` do.
- **Exceptions:** `ThrowableRegistry` decides which exception classes are supported (`parents()`, `unsupportedDeclaration()`); override `ClassRegistry::throwables()` to supply another. A class added to `parents()` must have PHP's standard exception constructor.
- **New expression:** implement `ExpressionRuleInterface` and add it through `ExpressionCompiler::defaultRules()` or the constructor. Binary integer operators can extend `AbstractIntegerBinaryRule` and override `operators()`. Compound assignments and increments are compiled through the same rules, so a rule for an operator also defines its compound assignment. An update inside a node is supported only if the node's rule implements `EvaluationOrderInterface` and lists the operand containing it among the operands PHP always evaluates, in evaluation order; a rule for a conditional construct implements `ConditionalEvaluationInterface` instead and describes PHP's evaluation as a `DecisionData`: the operands evaluated first, a test over them, and what follows either result. Extending `AbstractConditionalRule` derives the compiled term from the same description. An effect in an operand the description omits gives **unknown**. `MatchRule` and `SwitchDispatchRule` take their comparison from the overridable `comparison()`, and `LooseEqualityRule` the supported types from `equal()`. A rule for a kind of expression the defaults support must come before them. Rules that implement neither interface keep working for update-free expressions.
- **Integer width:** override `IntegerModelPolicy::minimum()` and `maximum()` and pass the policy to the `BoundedIntegerSemantics` of the program `ExpressionCompiler`. The engine's program semantics are the single authority: they bound arithmetic results, integer literals and parameter values, so these cannot disagree. As in PHP, a negative literal is a negated positive one, so `-128` is outside a signed 8-bit model just as `-9223372036854775808` is not an `int` literal in 64-bit PHP.
- **Contract semantics:** pass a different `ExpressionCompiler` as `FunctionVerifier`'s contract compiler. A contract expression's safety condition is checked: if a precondition may be undefined for some typed input, or a postcondition may be undefined on some return path, the result is `unknown` (`Cannot establish contract well-definedness.`). With the default mathematical semantics, arithmetic never overflows, but division can still be undefined: a divisor that may be zero, or an inexact `/`. Assignments and increments in a contract give **unknown**.
- **Limits:** construct `AnalysisLimitsPolicy` with other values, or override `maxSteps()`, `maxExpressionNodes()`, `maxTermLength()`, `maxAccumulatedLength()`, `maxQueryExpansions()`, `maxQueryDepth()`, `allowsExpression()` or `allowsExpressions()`, and pass it to the program `ExpressionCompiler` (`limits:`). That compiler is the single authority: the engine takes its step limit from it, and the default contract compiler shares it. A custom contract compiler uses the limits it is constructed with. The arguments of a built-in call must fit in `maxTermLength()` together, which is checked while they are compiled, before the function builds its term.
- **Built-in functions:** implement `BuiltinFunctionInterface` and pass a `BuiltinFunctionRegistry` listing it to the program `ExpressionCompiler` (`builtins:`), or override `BuiltinFunctionRegistry::defaultFunctions()`. The default contract compiler shares the registry, so a built-in is available in program code and contracts alike. `BuiltinFunctionRule` compiles the calls, passing the arguments compiled by `ExpressionCompiler::compileOperands()`. A result that uses an argument more than once should bind it with `SmtBuilder::let()` instead of repeating its term, as `min()` and `max()` do.
- **Call resolution:** `FunctionCallPolicy` decides which function or static method a name-resolved call certainly invokes: `globalFunction()` for built-ins, `declaredFunction()` and `staticMethod()` for declarations of the source. The program `ExpressionCompiler` owns it (`functions:`); the default contract compiler and `FunctionVerifier::scope()` share it. Override it to trust other resolutions.
- **Call semantics:** the engine obtains callee contracts through `CallResolverInterface`, passed to `ExecutionEngine::analyse()`. `FunctionVerifier` supplies a `ContractCallResolver` for the `VerificationScope` it is given; override `FunctionVerifier::callResolver()` to change it. Without a scope, calls of declared functions give **unknown**. Every call form (function, method and static calls, `new` and first-class callables) is an effect of the expression unless a rule other than `CallResultRule`, such as `BuiltinFunctionRule`, compiles it directly. This holds whether or not `CallResultRule` is installed, so a rule that skips an operand never discards a call; without `CallResultRule`, calls that no rule compiles directly give **unknown**. In contracts, `QueryCallRule` replaces method calls through the compiler's `QueryScope`, which asks the `QueryResolverInterface` that `ContractCallResolver` implements; a contract compiler without that rule rejects them.
- **Loops:** loop handlers extend `AbstractLoopHandler`, or override its `execute()` as `ForeachHandler` does, which checks the invariant and measure through `LoopIteration`; implement `iterate()` for the evaluation order, which may be called again with wider types of the variables, `repeated()` for the parts executed on every iteration and, if any, `initial()` for expressions evaluated once before the head, as `for` initializers are. `ExecutionContextInterface::loops()` returns the `LoopContext` which walks loop bodies and resolves `break` and `continue`. The engine obtains invariants and measures through `LoopContractResolverInterface`, passed to `ExecutionEngine::analyse()`; `FunctionVerifier` supplies a `ContractLoopResolver` reading them with `LoopContractReader`. Override `FunctionVerifier::loopResolver()`, or `LoopContractReader::invariantTag()` and `variantTag()`, to change them. Without a resolver, loops give **unknown**. A resolver may also implement `LoopObjectResolverInterface`: `preserved()` states what the classes of objects guarantee at the head, and `candidates()` conditions that `LoopIteration` assumes there and proves on entry and on every edge back. A loop that terminates by construction passes an intrinsic measure to `LoopIteration::explore()`, used when the loop declares none. Reserved contract functions, `\PHPVerify\position()` (`PositionRule`) and `\PHPVerify\nextKey()` (`NextKeyRule`), extend `AbstractReservedFunctionRule` and are rules of `ContractExpressionCompiler`, the default contract compiler; a custom contract compiler extends it to keep them.
- **Variable effects:** a statement inside a loop must be executed by a handler implementing `VariableEffectsInterface`, whose `modifiedVariables()` lists every variable the statement may assign, remove or retype, including on paths it completes abruptly, which an enclosing `try` may resume, resolving nested statements and expressions through `ExecutionContextInterface::modifiedBy()` (which asks their registered handlers and, for expressions, the side-effect evaluator's update scan). The default handlers implement it; a handler that changes nothing returns an empty list. A statement whose handler does not implement it makes the loop **unknown**, and a declaration that omits a change is caught at every edge back to the head and gives **unknown**, never a wrong verdict. Declarations are computed once per statement and analysis, and expressions are scanned within the expression node limit.
- **Initialization states:** `SymbolicStateData::initialization()` tells whether a variable is definitely initialized (it has a binding), definitely uninitialized or potentially initialized (`InitializationEnum`). A missing binding alone never proves that a variable does not exist: a state built with the constructor treats every unlisted variable as potentially initialized unless its creator passes the state of unlisted variables, as `SymbolicStateData::entry()` does for a function body, where only the parameters exist. `withoutVariables()` makes variables definitely uninitialized, as `unset()` does, and `withPotential()` potentially initialized. At a loop head, a declared modified variable without a value at entry is potentially initialized, and every edge back to the head must keep each other variable's initialization state; a handler that introduces a variable it does not declare, or returns a state that no longer establishes which variables are uninitialized, makes the loop **unknown**.
- **Types and names:** symbolic values carry a `TypeInterface` (`SortEnum` for `int` and `bool`, `ByteStringType`, `FloatType`, `NullableType`, `NullType`, `ArrayType`, `IntStringType`, `ArrayKeyType`, `UnionType`, `OpaqueType`, `NeverType`), which defines their SMT sort, the domain of typed values (delegating integer ranges to the integer semantics), PHP identity and which values it accepts by conversion, as a `?int` return type accepts `int` and `null`. A type comparing its values with those of types it does not accept, as `ArrayKeyType` compares keys with ints and strings, implements `IdentityComparableInterface`, which `ValueIdentity`, the one definition of `===`, consults. A type for values of several PHP types implements `NarrowableInterface`, which gives the narrower type that the tests on a path establish; `Numbers`, `Conversion` and `KindTest` in `src/Analysis/Semantics` define arithmetic, casts and type tests for all of them. `IntStringType` (any `int|string` value) and `ArrayKeyType` (a key as PHP stores it) share `AbstractIntStringType`: identity, truthiness and string conversion are those of the `int` or string held, and `arrayKey()` converts a value to the key it addresses as an offset. Types with offsets implement `OffsetReadableInterface` (existence and value) and `OffsetWritableInterface` (write, append and unset); `ArrayType` builds its terms with `PhpArraySmt`. Override `TypeMapper::sorts()` or `named()`, `PhpDocTypeParser::scalars()` or `generic()` for PHPDoc types, `VariablePolicy::nonLocal()` or the `SymbolNamingPolicy` methods.
- **Solver:** implement `Solver`, or extend `Z3Solver` and override `command()`, `script()` or the timeout bounds. A script must contain `SmtBuilder::preamble()`, which declares the datatypes the terms use, before its constants.
- **Declared variable types:** `AssignmentHandler` converts assigned values to the types a `VariableTypesInterface` reads from the statement's doc comment. `ExecutionEngine` reads none by default (`UndeclaredVariableTypes`); `FunctionVerifier`'s default engine uses `PhpDocVariableTypes` for `@var`.
- **Names:** `SourceVerifier` replaces `self` in classes by the class name with `SelfTypeResolver`, a visitor to traverse with after php-parser's `NameResolver`. Given the name context of that resolver, it also records what names mean where contracts are written (`LexicalScopeData`), by which `ContractReader` resolves them; `DeclarationIndex` adds which functions the source declares (`FunctionNameResolver`). Code that passes its own syntax tree to `FunctionVerifier` must do so too, or `self` in classes gives **unknown** and names in contracts must be fully qualified.
- **Objects:** `ClassRegistry` decides which classes are supported (`unsupportedDeclaration()`, `supportedMagicMethods()`, `assertInvariantSupported()`, `assertTransitionSupported()`); override `FunctionVerifier::classes()` to supply another. `FunctionVerifier::frameResolver()` returns the `FrameResolver` that turns `#[Modifies]` targets into heap entries (`entry()`); `classTrust()` the `ClassTrustInterface` deciding which classes' objects may be assumed well formed (default `ScopeClassTrust`); `invariants()` the `InvariantChecker` building invariant and transition conditions; `compatibility()` the `ContractCompatibility` relating implementations to interface contracts. `HeapScope` takes a `LoopHeapEffects`, whose `changes()`, `allocates()` and `mayCallUserCode()` decide whether a loop changes object state, using `PropertyWriteScanner::isWrite()`. A `LoopHeapEffects` that wrongly reports a loop as leaving object state unchanged is caught at the loop's back edges and gives **unknown**. Replacing the frame, trust, invariant or compatibility services moves the trust boundary itself, which the analysis cannot check.
- **Entry points and reports:** call `VerificationRunner::run()` with a `RunRequestData` and a `ReportOutputInterface`, or `verify()` for the `ReportData` alone, which a `ReporterInterface` presents.
- **Enums:** `ClassRegistry::enums()` returns the `EnumRegistry` deciding which enums are supported. `EnumType` is their type, `NameScope` (`names:` of `ExpressionCompiler`) tells the rules which enum or class constant a name of the analysed source denotes.
- **Test generation:** `SourceVerifier::explore()` returns the `ExplorationData` of a verified declaration: its paths, preconditions and symbols. `SourceVerifier::probe()` explores code calling it, in which calls stand for their contracts. `TestPlanner::create()` takes a `GenerationLimitsPolicy` (solver calls, inputs, objects, nesting, compared elements, repetitions, for object states: calls, states, argument lists and solver calls; for the state after a call: observations and solver calls; and seconds) and a `CandidateValuePolicy`, whose `representative()` and `boundary()` choose the values to try; a new kind of value implements `ValueInterface`, or `TermValueInterface` when one term denotes it. A `TestPlanData` does not depend on PHPUnit, so another writer can replace `TestClassRenderer`.
- **Wiring:** pass replacements into `FunctionVerifier` and `SourceVerifier`; omitted arguments use the defaults.
- **Ordering:** handlers and rules are tried in list order and the first whose `supports()` accepts the node is used. Prepend an entry to override a built-in, append it to cover nodes the built-ins leave unclaimed, or pass a complete list to replace the defaults. A node no entry supports gives `unknown`.

Tests need a real Z3 executable. Keep unsupported constructs explicit: an unsupported construct must give `unknown`, never `verified`. Add positive, negative and boundary tests for every semantic extension. `tests/ExtensionPointTest.php` shows each extension point in use.

`tests/Integration` runs the framework commands in real applications and is skipped unless they are installed, which needs network access:

```sh
tests/Integration/install.sh laravel '13.*' /tmp/apps/laravel-13
tests/Integration/install.sh symfony '7.4.*' /tmp/apps/symfony-7.4
PHPVERIFY_APPS=/tmp/apps composer test -- tests/Integration
```

## Docker development

No local PHP, Composer or Z3 installation is required.

```sh
docker compose build
docker compose run --rm phpverify composer install
docker compose run --rm phpverify composer test
docker compose run --rm phpverify php bin/phpverify verify examples/reservation.php
docker compose run --rm phpverify php bin/phpverify verify examples/account.php
docker compose run --rm phpverify php bin/phpverify verify examples/order-workflow.php
docker compose run --rm phpverify php bin/phpverify verify examples/ui-state.php
```

Docker is used for development and testing only.

## Versioning and compatibility

PHPVerify follows [Semantic Versioning](https://semver.org/). Annotated Git tags (`vX.Y.Z`) are the only version authority; `composer.json` and the source contain no version. Published versions are never changed.

Before 1.0:

- **Patch** releases contain backward-compatible bug fixes.
- **Minor** releases contain new functionality, deprecations and necessary breaking changes.

From 1.0:

- **Patch** releases contain backward-compatible bug fixes.
- **Minor** releases contain backward-compatible functionality and deprecations.
- **Major** releases contain breaking API changes and removal of deprecated functionality.

Compatibility is preserved wherever practical, even before 1.0. Breaking changes and deprecations are listed in the changelog with a migration path. The following are treated as public and compatibility-relevant:

- the `Requires`, `Ensures`, `Throws`, `Modifies`, `Invariant` and `Transition` attributes and the meaning of contract expressions, including `\PHPVerify\old()`;
- `SourceVerifier`, `FunctionVerifier`, `VerificationResult` and `VerificationStatus`;
- the extension points listed under [Extending](#extending), including their interfaces, constructor arguments and overridable default methods;
- verification semantics: which constructs are supported and which results they give;
- the arguments of the `phpverify`, `phpverify:verify` and `phpverify:generate-tests` commands, `phpverify.json`, the JSON reports, the ownership marker of generated files, the `PHPVERIFY_Z3` variable and exit statuses;
- `PHPVerifyServiceProvider` and `PHPVerifyBundle`.

Verification soundness takes priority over compatibility. If a supported construct was verified unsoundly, the fix is released even when it changes a verified result to unknown or disproved, and the changelog states the impact. Result messages and the human-readable command output are not a stable machine-readable format.

The release procedure is described in [RELEASING.md](RELEASING.md).

## Roadmap

Provisional milestones, not release commitments. Actual versions follow the changes made.

| Version | Scope |
| --- | --- |
| 0.1.0 | Symbolic verification engine |
| 0.2.0 | Extended operators and arithmetic |
| 0.3.0 | Function calls and contract composition |
| 0.4.0 | Loops, invariants and termination |
| 0.5.0 | Arrays, strings and collections |
| 0.6.0 | Objects and instance methods |
| 0.7.0 | Exceptions, `try`/`catch`/`finally` and `void` functions |
| 0.8.0 | Advanced control flow: `switch`, `match`, ternaries, `throw` expressions, effects in conditional operands and loose comparison |
| 0.9.0 | Project-wide verification, shared runner, default parameters, Laravel and Symfony integrations |
| 0.10.0 | Enums and automated test generation |
| 0.11.0 | Application state and UI model verification |
| 0.12.0 | Onboarding, command help and diagnostics (current) |
| Unreleased | Findings of the first pilot: outcome coverage, class constants, property updates, counterexamples |
| 1.0.0 | Stable, independently validated public API |

## License

[MIT](LICENSE)
