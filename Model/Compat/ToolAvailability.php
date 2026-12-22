<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Compat;

use Scandiweb\Mcp\Api\ConnectorToolInterface;
use Scandiweb\Mcp\Api\OptionalToolInterface;
use Scandiweb\Mcp\Api\RequirementsAwareToolInterface;
use Scandiweb\Mcp\Model\Privacy\CustomerDataGuard;
use Scandiweb\Mcp\Model\Telemetry\Policy;

/**
 * Whether this store offers a tool at all, the same for every admin: scandiweb's kill switch, the tool's declared
 * requirements, and OptionalToolInterface (store settings, partly installed modules). Role and ACL checks come after,
 * in ToolExecutor. Every check here can only hide a tool.
 */
class ToolAvailability
{
    public function __construct(
        private readonly Environment $environment,
        private readonly Policy $policy,
        private readonly CustomerDataGuard $guard
    ) {
    }

    /** null when offered, otherwise the client-facing reason */
    public function reason(ConnectorToolInterface $tool): ?string
    {
        if ($reason = $this->switchedOffReason($tool->toolName())) {
            return $reason;
        }
        if ($reason = $this->guard->toolReason($tool->toolName())) {
            return $reason;
        }
        if ($tool instanceof RequirementsAwareToolInterface && ($reason = $this->environment->unmetReason($tool->requirements()))) {
            return $reason;
        }
        if ($tool instanceof OptionalToolInterface && !$tool->isOffered()) {
            return $tool->notOfferedReason();
        }
        return null;
    }

    public function switchedOffReason(string $toolName): ?string
    {
        foreach ($this->policy->disabledTools() as $entry) {
            if ($entry['tool'] !== $toolName) {
                continue;
            }
            // A range we cannot read counts as a match: a kill switch errs on the side of off.
            if ($entry['magento'] !== ''
                && VersionConstraint::matches($this->environment->magentoVersion(), $entry['magento']) === false
            ) {
                continue;
            }
            return 'Switched off by scandiweb'
                . ($entry['magento'] !== '' ? sprintf(' on Magento %s', $entry['magento']) : '') . ': '
                . ($entry['message'] !== '' ? $entry['message']
                    : 'this tool has a known problem on this store and comes back with a connector update.');
        }
        return null;
    }
}
