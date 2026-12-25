<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Compat;

/**
 * The installed connector version. A Composer install knows it from the release tag; an app/code copy has no
 * Composer record, so it falls back to RELEASE, which is raised with every tag.
 */
class ModuleVersion
{
    public const PACKAGE = 'scandiweb/module-mcp';
    public const RELEASE = '2.4.11';

    private ?string $version = null;

    public function installed(): string
    {
        return $this->version ??= $this->fromComposer() ?? self::RELEASE;
    }

    /** True when the installed version is lower than $version (false when either cannot be read). */
    public function isOlderThan(string $version): bool
    {
        return VersionConstraint::isVersion($version) && VersionConstraint::isVersion($this->installed())
            && version_compare($this->installed(), $version, '<');
    }

    private function fromComposer(): ?string
    {
        if (!class_exists(\Composer\InstalledVersions::class) || !\Composer\InstalledVersions::isInstalled(self::PACKAGE)) {
            return null;
        }
        $pretty = ltrim((string)\Composer\InstalledVersions::getPrettyVersion(self::PACKAGE), 'vV');
        // dev-main and similar branch installs carry no number; RELEASE is closer than nothing.
        return VersionConstraint::isVersion($pretty) ? $pretty : null;
    }
}
