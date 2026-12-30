<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use Composer\InstalledVersions;

/**
 * Version of the package as Composer installed it.
 */
final readonly class PackageVersion
{
    private const string PACKAGE = 'phpverify/phpverify';

    /**
     * @param string $root Name of the root package.
     * @param string|null $installed Installed version, or null when Composer does not know the package.
     */
    public function __construct(private string $root, private ?string $installed) {}

    /**
     * Reads the version from Composer's metadata.
     *
     * @return self Installed version.
     */
    public static function installed(): self
    {
        return class_exists(InstalledVersions::class)
            ? new self(InstalledVersions::getRootPackage()['name'], InstalledVersions::isInstalled(self::PACKAGE) ? InstalledVersions::getPrettyVersion(self::PACKAGE) : null)
            : new self('', null);
    }

    /**
     * Describes the version; the metadata of a root package is that of its last installation, so none is claimed for it.
     *
     * @return string Name and version.
     */
    public function describe(): string
    {
        return 'PHPVerify ' . ($this->root === self::PACKAGE ? 'development checkout' : $this->installed ?? 'unknown version');
    }
}
