<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Compat;

use Scandiweb\Mcp\Model\Telemetry\Policy;
use Scandiweb\Mcp\Model\Tool\ToolBox;

/**
 * What store_info, the admin config page, the admin system message and telemetry say about compatibility.
 */
class CompatReport
{
    public function __construct(
        private readonly Environment $environment,
        private readonly ModuleVersion $moduleVersion,
        private readonly Policy $policy,
        private readonly ToolAvailability $availability,
        private readonly ToolBox $toolBox
    ) {
    }

    /**
     * Notices for people, most serious first: read-only, below the supported minimum, update available, untested Magento.
     *
     * @return string[]
     */
    public function notices(): array
    {
        $notices = [];
        if ($this->policy->isReadOnly()) {
            $notices[] = $this->policy->readOnlyReason();
        }
        if ($belowMinimum = $this->policy->belowMinimumNotice()) {
            $notices[] = $belowMinimum;
        }
        if ($latest = $this->policy->updateAvailable()) {
            $notices[] = sprintf('AI connector update available: %s (installed %s).', $latest, $this->moduleVersion->installed());
        }
        if ($untested = $this->environment->untestedNotice()) {
            $notices[] = $untested;
        }
        return $notices;
    }

    public function isSerious(): bool
    {
        return $this->policy->isBelowMinimum() || $this->policy->isDisabled() || $this->policy->isReadOnly();
    }

    /**
     * @return array<string, string> tool name => why this store does not offer it (same for every admin)
     */
    public function unavailableTools(): array
    {
        $out = [];
        foreach ($this->toolBox->members() as $name => $tool) {
            if ($reason = $this->availability->reason($tool)) {
                $out[$name] = $reason;
            }
        }
        return $out;
    }

    public function summary(bool $withTools = true): array
    {
        $out = [
            'connector_version' => $this->moduleVersion->installed(),
            'magento' => $this->environment->magentoVersion(),
            'edition' => $this->environment->editionLabel(),
            'tested_magento' => $this->environment->testedRange(),
            'tested' => $this->environment->isTestedVersion(),
            'features' => $this->environment->features(),
        ];
        if ($latest = $this->policy->updateAvailable()) {
            $out['update_available'] = $latest;
        }
        if ($notices = $this->notices()) {
            $out['notices'] = $notices;
        }
        if ($withTools) {
            $out['tools_not_available'] = (object)$this->unavailableTools();
        }
        return $out;
    }
}
