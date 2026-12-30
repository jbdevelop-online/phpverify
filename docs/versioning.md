# Versioning

PHPVerify follows [Semantic Versioning](https://semver.org/). Breaking changes are made in major releases only and listed in the [changelog](../CHANGELOG.md) with a migration path.

The public API consists of:

- the contract attributes and the meaning of contract expressions;
- `SourceVerifier`, `FunctionVerifier`, `VerificationResult` and `VerificationStatus`;
- the [extension points](development.md#extending);
- which PHP is supported and which results it gives;
- command arguments, exit statuses, `phpverify.json`, the JSON reports, the marker of generated files and `PHPVERIFY_Z3`;
- `PHPVerifyServiceProvider` and `PHPVerifyBundle`.

Messages and text reports may change in any release.

Soundness takes priority: if a result was wrongly `verified`, the correction is released as a fix even though the result changes. The changelog states the impact.
