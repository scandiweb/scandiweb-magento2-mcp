<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Telemetry;

use Magento\Framework\FlagManager;
use Scandiweb\Mcp\Model\Compat\ModuleVersion;
use Scandiweb\Mcp\Model\Compat\VersionConstraint;

/**
 * Remote policy from scandiweb's collector: kill switches and update notices. Sender stores it only when the reply's
 * HMAC signature checks out; the last accepted policy is kept when the collector is unreachable or a reply is bad.
 * Every key can only switch something off or add a notice; unknown keys and bad values are dropped.
 */
class Policy
{
    private const FLAG = 'scandiweb_mcp_remote_policy';
    private const TOOL_NAME = '/^[a-z][a-z0-9_]{0,63}$/';
    private const MAX_TOOLS = 200;

    private ?array $cached = null;

    public function __construct(
        private readonly FlagManager $flagManager,
        private readonly ModuleVersion $moduleVersion
    ) {
    }

    public function save(array $policy): void
    {
        $this->cached = self::sanitize($policy) + ['received_at' => time()];
        $this->flagManager->saveFlag(self::FLAG, $this->cached);
    }

    public function get(): array
    {
        if ($this->cached === null) {
            $stored = $this->flagManager->getFlagData(self::FLAG);
            $stored = is_array($stored) ? $stored : [];
            $this->cached = self::sanitize($stored) + ['received_at' => (int)($stored['received_at'] ?? 0)];
        }
        return $this->cached;
    }

    /**
     * @return array{disabled: bool, read_only: bool, message: string, min_module_version: string,
     *     latest_module_version: string, disabled_tools: array<int, array{tool: string, magento: string, message: string}>}
     */
    public static function sanitize(array $policy): array
    {
        $tools = [];
        $entries = is_array($policy['disabled_tools'] ?? null) ? array_values($policy['disabled_tools']) : [];
        foreach (array_slice($entries, 0, self::MAX_TOOLS) as $entry) {
            $entry = is_string($entry) ? ['tool' => $entry] : $entry;
            if (!is_array($entry) || !is_string($entry['tool'] ?? null) || !preg_match(self::TOOL_NAME, $entry['tool'])) {
                continue;
            }
            $tools[] = [
                'tool' => $entry['tool'],
                // An unreadable range is kept: ToolAvailability then switches the tool off on every version.
                'magento' => is_string($entry['magento'] ?? null) ? mb_substr(trim($entry['magento']), 0, 100) : '',
                'message' => is_string($entry['message'] ?? null) ? mb_substr(trim($entry['message']), 0, 300) : '',
            ];
        }
        return [
            'disabled' => (bool)($policy['disabled'] ?? false),
            'read_only' => (bool)($policy['read_only'] ?? false),
            'message' => mb_substr((string)(is_scalar($policy['message'] ?? null) ? $policy['message'] : ''), 0, 500),
            'min_module_version' => self::version($policy['min_module_version'] ?? null),
            'latest_module_version' => self::version($policy['latest_module_version'] ?? null),
            'disabled_tools' => $tools,
        ];
    }

    public function isDisabled(): bool
    {
        return $this->get()['disabled'];
    }

    public function isReadOnly(): bool
    {
        return $this->get()['read_only'];
    }

    public function readOnlyReason(): string
    {
        return 'The connector is read-only right now (set by scandiweb).';
    }

    /** Below the supported minimum is a notice only: writes and approvals stay on. */
    public function isBelowMinimum(): bool
    {
        $min = $this->get()['min_module_version'];
        return $min !== '' && $this->moduleVersion->isOlderThan($min);
    }

    public function belowMinimumNotice(): ?string
    {
        return $this->isBelowMinimum() ? sprintf(
            'This AI connector version (%s) is below the minimum supported (%s); please update.',
            $this->moduleVersion->installed(),
            $this->get()['min_module_version']
        ) : null;
    }

    /** Newer release announced by scandiweb, or null when this one is current. */
    public function updateAvailable(): ?string
    {
        $latest = $this->get()['latest_module_version'];
        return $latest !== '' && $this->moduleVersion->isOlderThan($latest) ? $latest : null;
    }

    /** @return array<int, array{tool: string, magento: string, message: string}> */
    public function disabledTools(): array
    {
        return $this->get()['disabled_tools'];
    }

    public function message(): string
    {
        return $this->get()['message'] ?: 'The AI connector was switched off by scandiweb.';
    }

    private static function version(mixed $value): string
    {
        $value = is_string($value) ? ltrim(trim($value), 'vV') : '';
        return VersionConstraint::isVersion($value) ? $value : '';
    }
}
