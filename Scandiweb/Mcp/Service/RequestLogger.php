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

use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Config\Source\LogLevel;

/**
 * Audit trail in var/log/scandiweb_mcp.log, on by default.
 *
 * Tool writes run outside the admin area, so Magento's own admin action log does
 * not see them; this log is the record of who did what through MCP. Each tool
 * call line carries the admin user, the OAuth client, the tool, its action and
 * the entity ids involved. Server-side errors are always logged, whatever the
 * setting, because their detail is no longer returned to the client.
 */
class RequestLogger
{
    /** Argument/result keys that identify the entity a tool call touched. */
    private const ENTITY_KEY_PATTERN = '/^(id|sku|skus|identifier|entity_type|[a-z_]+_ids?)$/';

    private const MAX_LIST_ITEMS = 20;

    public function __construct(
        private LoggerInterface $logger,
        private Config $config
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->config->isLoggingEnabled();
    }

    private function isDebug(): bool
    {
        return $this->config->getLogLevel() === LogLevel::LEVEL_DEBUG;
    }

    /**
     * @param array<string,mixed> $arguments tool arguments
     * @param array<string,mixed> $result    tool result envelope (for ids of created entities)
     * @param array{admin_id?:?int,client_id?:?string,auth?:?string,ip?:?string} $identity
     */
    public function logToolCall(
        string $tool,
        bool $isError,
        ?string $error,
        array $arguments = [],
        array $result = [],
        array $identity = []
    ): void {
        if (!$this->isEnabled()) {
            return;
        }

        $context = [
            'admin_id'  => $identity['admin_id'] ?? null,
            'client_id' => $identity['client_id'] ?? null,
            'auth'      => $identity['auth'] ?? null,
            'ip'        => $identity['ip'] ?? null,
            'tool'      => $tool,
            'action'    => isset($arguments['action']) && is_scalar($arguments['action']) ? (string)$arguments['action'] : null,
            'entity'    => $this->entityContext($arguments, $result),
            'error'     => $isError,
        ];
        if ($isError && $error !== null) {
            $context['message'] = $error;
        }
        if ($this->isDebug()) {
            $context['arguments'] = $arguments;
        }

        $this->logger->info('tools/call', $context);
    }

    public function logAuth(bool $success, ?int $adminId, ?string $error, ?string $ip, ?string $clientId = null): void
    {
        if (!$this->isEnabled()) {
            return;
        }
        $this->logger->info('auth', array_filter([
            'success'   => $success,
            'admin_id'  => $adminId,
            'client_id' => $clientId,
            'ip'        => $ip,
            'error'     => $success ? null : $error,
        ], static fn($v) => $v !== null));
    }

    /**
     * OAuth lifecycle events: client registered, consent approved/denied, token
     * issued/revoked, client deleted.
     *
     * @param array<string,mixed> $context
     */
    public function logOAuth(string $event, array $context = []): void
    {
        if (!$this->isEnabled()) {
            return;
        }
        $this->logger->info('oauth/' . $event, array_filter($context, static fn($v) => $v !== null));
    }

    /**
     * Log an unexpected error with full detail and return a short reference the
     * client can be given instead of the message.
     */
    public function logException(string $where, \Throwable $e): string
    {
        $reference = bin2hex(random_bytes(4));
        $this->logger->error(sprintf('%s failed [ref %s]: %s', $where, $reference, $e->getMessage()), ['exception' => $e]);

        return $reference;
    }

    /**
     * @param array<string,mixed> $arguments
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private function entityContext(array $arguments, array $result): array
    {
        $entity = $this->pickEntityKeys($arguments);
        $data   = isset($result['data']) && is_array($result['data']) ? $result['data'] : [];
        foreach ($this->pickEntityKeys($data) as $key => $value) {
            $entity += [$key => $value]; // arguments win; results add ids created by the call
        }

        return $entity;
    }

    /**
     * @param array<string,mixed> $source
     * @return array<string,mixed>
     */
    private function pickEntityKeys(array $source): array
    {
        $picked = [];
        foreach ($source as $key => $value) {
            if (!is_string($key) || !preg_match(self::ENTITY_KEY_PATTERN, $key)) {
                continue;
            }
            if (is_scalar($value)) {
                $picked[$key] = $value;
            } elseif (is_array($value)) {
                $picked[$key] = array_slice(array_values(array_filter($value, 'is_scalar')), 0, self::MAX_LIST_ITEMS);
            }
        }

        return $picked;
    }
}
