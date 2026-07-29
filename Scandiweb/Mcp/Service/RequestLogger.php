<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Service;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Config\Source\LogLevel;

/**
 * Optional request logging to var/log/scandiweb_mcp.log, gated by store config.
 * No-op unless "Enable Request Logging" is on, so it is cheap to call everywhere.
 */
class RequestLogger
{
    private const XML_ENABLED = 'scandiweb_mcp/logging/enabled';
    private const XML_LEVEL   = 'scandiweb_mcp/logging/log_level';

    public function __construct(
        private LoggerInterface $logger,
        private ScopeConfigInterface $scopeConfig
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_ENABLED);
    }

    private function isDebug(): bool
    {
        return $this->scopeConfig->getValue(self::XML_LEVEL) === LogLevel::LEVEL_DEBUG;
    }

    /**
     * @param array<string,mixed> $arguments
     */
    public function logToolCall(string $tool, bool $isError, ?string $error, array $arguments = []): void
    {
        if (!$this->isEnabled()) {
            return;
        }
        $context = ['tool' => $tool, 'error' => $isError];
        if ($isError && $error !== null) {
            $context['message'] = $error;
        }
        if ($this->isDebug()) {
            $context['arguments'] = $arguments;
        }
        $this->logger->info('tools/call', $context);
    }

    public function logAuth(bool $success, ?int $adminId, ?string $error, ?string $ip): void
    {
        if (!$this->isEnabled()) {
            return;
        }
        $this->logger->info('auth', array_filter([
            'success'  => $success,
            'admin_id' => $adminId,
            'ip'       => $ip,
            'error'    => $success ? null : $error,
        ], static fn($v) => $v !== null));
    }
}
