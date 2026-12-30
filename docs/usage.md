# Usage

## Commands

```bash
vendor/bin/phpverify verify [options] [--] [<file-or-directory>...]
vendor/bin/phpverify generate-tests [options] [--] [<file-or-directory>...]
vendor/bin/phpverify help [<command>]
```

| Option | Effect |
| --- | --- |
| `--config=FILE` | Use this file instead of `phpverify.json` in the current directory |
| `--exclude=PATH` | Exclude a file or directory; repeatable, with `*` and `?` within a path segment |
| `--format=text\|json` | Choose the report format |
| `--check` | `generate-tests` only: report outdated tests without writing |
| `--overwrite=FILE` | `generate-tests` only: replace an edited file |

Paths on the command line replace the configured ones. Directories are searched for `.php` files; named files may have any extension.

## Configuration

`phpverify.json` contains paths relative to itself. Unknown keys are errors.

```json
{
    "paths": ["src"],
    "exclude": ["src/Legacy"],
    "tests": {"path": "tests/Contract", "namespace": "Tests\\Contract"},
    "cache": "var/phpverify",
    "acceptAssumptions": false
}
```

| Key | Meaning |
| --- | --- |
| `paths`, `exclude` | Files and directories to analyse or leave out |
| `tests` | Location and namespace of [generated tests](generated-tests.md) |
| `cache` | Directory for solver answers. Do not commit it, and restore it only from trusted runs: proofs rely on it. |
| `acceptAssumptions` | Accept gaps in the [project search](#project-search) |

## Exit statuses

| Status | `verify` | `generate-tests` |
| --- | --- | --- |
| 0 | Everything is verified. | Files are current, written or retained. With `--check`, all are current. |
| 1 | A contract is disproved and nothing is unknown. | A file needs attention, such as an edited or obsolete one. |
| 2 | Something is unknown, a problem occurred or no contract was found. | A problem made the run incomplete. |

Invalid arguments, an invalid configuration and a failing Z3 always give 2. `generate-tests` does not fail for unverified declarations, so run `verify` as well:

```json
{
    "scripts": {
        "contracts": ["phpverify verify", "phpverify generate-tests --check"]
    }
}
```

## Reports

The text report has one line per declaration and a summary. A counterexample is printed as

- `Counterexample:` when the declaration can be called with these values, or
- `Not excluded by the proof, and possibly never reached:` when an invariant or a stronger postcondition may rule them out. The result is then `unknown`.

`--format=json` writes one document:

| Field | Contents |
| --- | --- |
| `version` | `1`; raised when a field is removed or changes meaning |
| `status`, `exitCode` | Outcome of the run |
| `summary` | Numbers of files, declarations and results |
| `results` | Per declaration: `file`, `line`, `declaration`, `class`, `name`, `status`, `message`, `causeLine`, `counterexample`, `counterexampleKind`, `inputs`, `assumedUndeclared`, `obstacles` |
| `problems` | Files or settings that could not be read |
| `objectsCreatedAt`, `objectsChangedAt` | Code for which objects are not [assumed well-formed](objects.md#trust) |
| `classesExtendedIn` | Other files whose classes may extend an analysed one |

## Project search

Selected files are verified as one project: declarations in one file can use contracts from another. Names declared more than once are not resolved.

The meaning of `min()` in a namespace, and whether a class has subclasses, also depends on files that are not selected. The commands therefore search the nearest directory with a `composer.json`, including installed packages, without running code. Files they find may make a result `unknown`; the message names them.

- Write `\min()` or import the function to make a call independent of other files.
- Declare a class `final` where it is not meant to be extended.
- Set `acceptAssumptions` where the search cannot be complete. Reports then list the functions assumed to be undeclared.

Code that is generated later or loaded from elsewhere is not found.

## Z3 in Docker and continuous integration

```dockerfile
RUN apt-get update && apt-get install -y --no-install-recommends z3 && rm -rf /var/lib/apt/lists/*
```

Use the same Z3 version everywhere, since another one can select other test inputs. Z3 is not needed to run generated tests.
