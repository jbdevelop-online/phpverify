# Releasing

The Git tag `vX.Y.Z` is the only source of the version. Never move or recreate a published tag; correct a release with a new patch release. See [Versioning](docs/versioning.md) for choosing the number.

1. On a branch from `main`, move the `Unreleased` entries in `CHANGELOG.md` to a dated section, update its links, and update the documentation.
2. Run the checks:

   ```bash
   composer validate --strict
   composer audit
   composer test
   php bin/phpverify verify examples/reservation.php
   ```

3. Open a pull request, and merge it after review.
4. Tag the merged commit:

   ```bash
   git switch main
   git pull --ff-only origin main
   git tag -a vX.Y.Z -m "PHPVerify X.Y.Z"
   git push origin vX.Y.Z
   ```

5. Create the GitHub release with the changelog section as its notes:

   ```bash
   gh release create vX.Y.Z --verify-tag --title "PHPVerify X.Y.Z" --notes-file <notes-file>
   ```

6. Confirm that Packagist lists the version and that it installs in an empty project:

   ```bash
   composer require --dev phpverify/phpverify
   ```

For the first release, submit the repository at [packagist.org](https://packagist.org/packages/submit) after pushing the tag, and enable automatic updates.
