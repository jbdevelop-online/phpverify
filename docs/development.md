# Development

## Setup

With PHP, Composer and Z3 installed:

```bash
composer install
composer test
```

With Docker:

```bash
docker compose build
docker compose run --rm phpverify composer install
docker compose run --rm phpverify composer test
```

The tests in `tests/Integration` need framework applications and are skipped without them:

```bash
tests/Integration/install.sh laravel '13.*' /tmp/apps/laravel-13
tests/Integration/install.sh symfony '7.4.*' /tmp/apps/symfony-7.4
PHPVERIFY_APPS=/tmp/apps composer test -- tests/Integration
```

An unsupported construct must give `unknown`, never `verified`. Add positive, negative and boundary tests for every change of semantics.

## Structure

| Path | Contents |
| --- | --- |
| `src/` | Entry points and contract attributes |
| `src/Contract/` | Reading of signatures and contracts |
| `src/Analysis/` | Symbolic execution, types, heap and SMT terms |
| `src/Verification/` | Proof obligations, class trust and results |
| `src/Solver/` | Z3 integration and caching |
| `src/Project/` | Source files and project search |
| `src/Generation/` | Test generation |
| `src/Runner/` | Commands, configuration and reports |
| `src/Bridge/` | Laravel and Symfony integration |

## Extending

Every collaborator is passed into a constructor, and defaults are overridable methods. Handlers and rules are tried in order; the first that supports a node is used.

| To change | Use |
| --- | --- |
| Statements | `StatementHandlerInterface`, `ExecutionEngine::defaultHandlers()` |
| Expressions | `ExpressionRuleInterface`, `ExpressionCompiler::defaultRules()` |
| Built-in functions | `BuiltinFunctionInterface`, `BuiltinFunctionRegistry` |
| Loops | `AbstractLoopHandler`, `VariableEffectsInterface` |
| Calls | `FunctionCallPolicy`, `CallResolverInterface`, `FunctionVerifier::callResolver()` |
| Integer range | `IntegerModelPolicy` |
| Analysis limits | `AnalysisLimitsPolicy` |
| Classes, enums and exceptions | `ClassRegistry`, `EnumRegistry`, `ThrowableRegistry` |
| Class trust | `ClassTrustInterface`, `FunctionVerifier::classTrust()` |
| Solver | `Solver`, `Z3Solver` |
| Test generation | `GenerationLimitsPolicy`, `CandidateValuePolicy`, `ValueInterface` |
| Runs and reports | `VerificationRunner`, `ReportOutputInterface`, `ReporterInterface` |

[`ExtensionPointTest.php`](../tests/ExtensionPointTest.php) shows them in use.
