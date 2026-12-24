<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Compat;

use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Scandiweb\Mcp\Api\Data\Requirement;
use Scandiweb\Mcp\Model\Inventory\Msi;

/**
 * The one place that knows which Magento this is: version, edition and the optional modules the tools care about.
 * Tools never ask "which Magento is this?" themselves; they declare Requirements and this class checks them.
 * Built only on @api calls that are the same in 2.4.4–2.4.9 (ProductMetadataInterface, Module\Manager).
 */
class Environment
{
    /** Magento release lines this connector is tested on (docs/compatibility.md). Others work, with a notice. */
    public const TESTED_LINES = ['2.4.4', '2.4.5', '2.4.6', '2.4.7', '2.4.8', '2.4.9'];

    public const MSI = 'msi';
    public const ROLE_SCOPES = 'role_scopes';
    public const STAGING = 'staging';
    public const B2B = 'b2b';
    public const HYVA_CMS = 'hyva_cms';
    public const SNOWDOG_MENU = 'snowdog_menu';
    public const CART_RULES = 'cart_rules';
    public const CATALOG_RULES = 'catalog_rules';

    /** Optional features: modules that must be enabled, a class that must exist (code really installed), label. */
    private const FEATURES = [
        self::ROLE_SCOPES => [['Magento_AdminGws'], null, 'Adobe Commerce role scopes (Magento_AdminGws)'],
        self::STAGING => [['Magento_Staging'], null, 'Adobe Commerce content staging (Magento_Staging)'],
        self::B2B => [['Magento_Company'], null, 'Adobe Commerce B2B (Magento_Company)'],
        self::HYVA_CMS => [['Hyva_CmsMagento'], 'Hyva\CmsMagento\Api\PageRepositoryInterface', 'Hyvä CMS (Hyva_CmsMagento)'],
        self::SNOWDOG_MENU => [['Snowdog_Menu'], 'Snowdog\Menu\Api\MenuRepositoryInterface', 'Snowdog Menu (Snowdog_Menu)'],
        self::CART_RULES => [['Magento_SalesRule'], 'Magento\SalesRule\Api\RuleRepositoryInterface', 'cart price rules (the Magento_SalesRule module)'],
        self::CATALOG_RULES => [['Magento_CatalogRule'], 'Magento\CatalogRule\Api\CatalogRuleRepositoryInterface', 'catalog price rules (the Magento_CatalogRule module)'],
    ];
    private const EDITIONS = ['Community' => 'Magento Open Source', 'Enterprise' => 'Adobe Commerce', 'B2B' => 'Adobe Commerce B2B'];

    private array $features = [];

    public function __construct(
        private readonly ProductMetadataInterface $productMetadata,
        private readonly ModuleManager $moduleManager,
        private readonly Msi $msi
    ) {
    }

    /** e.g. "2.4.7-p10" */
    public function magentoVersion(): string
    {
        return (string)$this->productMetadata->getVersion();
    }

    /** Community, Enterprise or B2B (ProductMetadataInterface::getEdition) */
    public function edition(): string
    {
        return (string)$this->productMetadata->getEdition();
    }

    public function editionLabel(): string
    {
        return self::EDITIONS[$this->edition()] ?? $this->edition();
    }

    public function isCommerce(): bool
    {
        return in_array($this->edition(), ['Enterprise', 'B2B'], true);
    }

    public function isTestedVersion(): bool
    {
        return VersionConstraint::isVersion($this->magentoVersion())
            && in_array(VersionConstraint::line($this->magentoVersion()), self::TESTED_LINES, true);
    }

    public function testedRange(): string
    {
        return self::TESTED_LINES[0] . ' – ' . self::TESTED_LINES[count(self::TESTED_LINES) - 1];
    }

    /** Plain-language notice when this Magento is outside the tested lines; null when it is inside. */
    public function untestedNotice(): ?string
    {
        if ($this->isTestedVersion()) {
            return null;
        }
        if (!VersionConstraint::isVersion($this->magentoVersion())) {
            return sprintf('The Magento version could not be read ("%s"), so features that need a specific version are off.', $this->magentoVersion());
        }
        return sprintf(
            'Magento %s is outside the versions this AI connector is tested on (%s). It should work; if something fails, tell scandiweb.',
            $this->magentoVersion(),
            $this->testedRange()
        );
    }

    public function hasModule(string $module): bool
    {
        return $this->moduleManager->isEnabled($module);
    }

    public function has(string $feature): bool
    {
        if (!array_key_exists($feature, $this->features)) {
            $this->features[$feature] = match (true) {
                $feature === self::MSI => $this->msi->isEnabled(),
                isset(self::FEATURES[$feature]) => $this->detect(...self::FEATURES[$feature]),
                default => false,
            };
        }
        return $this->features[$feature];
    }

    public function featureLabel(string $feature): string
    {
        return $feature === self::MSI ? 'Magento Inventory (MSI)' : (self::FEATURES[$feature][2] ?? $feature);
    }

    /** "Not supported in this store: needs X." for one feature. */
    public function missingFeatureReason(string $feature): string
    {
        return $this->reason([$this->featureLabel($feature)]);
    }

    /**
     * @return array<string, bool|string> feature => present; MSI is "full", "partial" or "none"
     */
    public function features(): array
    {
        $out = [];
        foreach (array_merge([self::MSI], array_keys(self::FEATURES)) as $feature) {
            $out[$feature] = $this->has($feature);
        }
        $out[self::MSI] = $out[self::MSI] ? 'full' : ($this->msi->isPartial() ? 'partial' : 'none');
        return $out;
    }

    /**
     * @param Requirement[] $requirements
     * @return string|null null when all hold, otherwise the client-facing reason
     */
    public function unmetReason(array $requirements): ?string
    {
        $needs = [];
        foreach ($requirements as $requirement) {
            if ($requirement instanceof Requirement && !$this->holds($requirement)) {
                $needs[] = $this->label($requirement);
            }
        }
        if ($needs === []) {
            return null;
        }
        $reason = $this->reason(array_unique($needs));
        foreach ($requirements as $requirement) {
            if ($requirement instanceof Requirement && $requirement->kind === Requirement::MAGENTO) {
                return rtrim($reason, '.') . sprintf(' (this store runs %s %s).', $this->editionLabel(), $this->magentoVersion());
            }
        }
        return $reason;
    }

    public function holds(Requirement $requirement): bool
    {
        return match ($requirement->kind) {
            // An unreadable version or constraint never satisfies a version requirement.
            Requirement::MAGENTO => VersionConstraint::matches($this->magentoVersion(), $requirement->value) === true,
            Requirement::EDITION => $requirement->value === Requirement::B2B ? $this->edition() === 'B2B' : $this->isCommerce(),
            Requirement::MODULE => $this->hasModule($requirement->value),
            Requirement::FEATURE => $this->has($requirement->value),
            default => false,
        };
    }

    private function label(Requirement $requirement): string
    {
        return match ($requirement->kind) {
            Requirement::MAGENTO => VersionConstraint::describe($requirement->value),
            Requirement::EDITION => $requirement->value === Requirement::B2B ? 'Adobe Commerce B2B' : 'Adobe Commerce',
            Requirement::MODULE => $requirement->label !== '' ? sprintf('%s (%s)', $requirement->label, $requirement->value) : $requirement->value,
            Requirement::FEATURE => $this->featureLabel($requirement->value),
            default => $requirement->value,
        };
    }

    private function reason(array $needs): string
    {
        return 'Not supported in this store: needs ' . implode(' and ', $needs) . '.';
    }

    private function detect(array $modules, ?string $class, string $label): bool
    {
        foreach ($modules as $module) {
            if (!$this->moduleManager->isEnabled($module)) {
                return false;
            }
        }
        return $class === null || interface_exists($class) || class_exists($class);
    }
}
