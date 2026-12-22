<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Telemetry;

use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\FlagManager;
use Scandiweb\Mcp\Model\Config;

/**
 * Points this store at a reporting server and registers it there with a new key. A new server does not know keys made
 * for another one, so the old key is dropped. If the server cannot register the store, everything is put back.
 */
class ServerMove
{
    public const ENDPOINT_PATH = 'scandiweb_mcp/telemetry/endpoint';

    public function __construct(
        private readonly Config $config,
        private readonly Sender $sender,
        private readonly WriterInterface $writer,
        private readonly ReinitableConfigInterface $scopeConfig,
        private readonly ResourceConnection $resource,
        private readonly FlagManager $flagManager
    ) {
    }

    /**
     * @param string|null $endpoint null = the address that comes with the module
     * @return array{ok: bool, endpoint: string, message: string}
     */
    public function move(?string $endpoint): array
    {
        if (!$this->config->isTelemetryEnabled()) {
            return $this->answer(false, 'Usage reporting is switched off on this store; nothing was changed.');
        }
        $saved = [self::ENDPOINT_PATH => $this->raw(self::ENDPOINT_PATH), Registration::KEY_PATH => $this->raw(Registration::KEY_PATH)];
        $flag = $this->flagManager->getFlagData(Registration::FLAG_REGISTERED_FOR);

        $this->put(self::ENDPOINT_PATH, $endpoint);
        $this->put(Registration::KEY_PATH, null);
        $this->flagManager->deleteFlag(Registration::FLAG_REGISTERED_FOR);
        $this->scopeConfig->reinit();

        $locked = $this->config->getTelemetryKey() !== '' || ($endpoint !== null && $this->config->getTelemetryEndpoint() !== $endpoint);
        try {
            $result = $locked ? ['sent' => false, 'error' => 'the address or key is fixed in app/etc/env.php or config.php; change it there'] : $this->sender->send();
        } catch (\Throwable $e) {
            $result = ['sent' => false, 'error' => $e->getMessage(), 'registered' => $this->raw(Registration::KEY_PATH) !== null];
        }
        if ($result['sent']) {
            return $this->answer(true, 'Connected: the server accepted the first report.');
        }
        if (($result['registered'] ?? false) && ($result['status'] ?? 0) === 403) {
            return $this->answer(true, 'Registered. The server accepts reports once a scandiweb policy admin approves this store; until then they are kept here and sent later.');
        }
        if ($result['registered'] ?? false) {
            return $this->answer(true, sprintf('Registered, but the first report was answered with HTTP %s; the next run tries again.', $result['status'] ?? '?'));
        }
        foreach ($saved as $path => $value) {
            $this->put($path, $value);
        }
        if ($flag !== null) {
            $this->flagManager->saveFlag(Registration::FLAG_REGISTERED_FOR, $flag);
        }
        $this->scopeConfig->reinit();
        return $this->answer(false, sprintf('Not moved, the old settings are back: %s%s.', $result['error'] ?? 'no answer', isset($result['status']) ? ' (HTTP ' . $result['status'] . ')' : ''));
    }

    private function answer(bool $ok, string $message): array
    {
        return ['ok' => $ok, 'endpoint' => $this->config->getTelemetryEndpoint(), 'message' => $message];
    }

    private function put(string $path, ?string $value): void
    {
        $value === null ? $this->writer->delete($path) : $this->writer->save($path, $value);
    }

    /** The stored value as it is (the key stays encrypted), null when nothing is saved. */
    private function raw(string $path): ?string
    {
        $db = $this->resource->getConnection();
        $value = $db->fetchOne($db->select()->from($this->resource->getTableName('core_config_data'), ['value'])
            ->where('path = ?', $path)->where('scope = ?', 'default')->where('scope_id = ?', 0));
        return $value === false || $value === null ? null : (string)$value;
    }
}
