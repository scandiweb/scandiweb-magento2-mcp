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
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\FlagManager;
use Magento\Framework\HTTP\Client\CurlFactory;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Compat\ModuleVersion;

/**
 * A store without a key makes its own and registers it once, so reporting works without anyone typing a secret.
 */
class Registration
{
    public const HEADER = 'X-Scandiweb-Register';
    private const FLAG_REGISTERED_FOR = 'scandiweb_mcp_telemetry_registered_for';
    private const KEY_PATH = 'scandiweb_mcp/telemetry/key';

    public function __construct(
        private readonly CurlFactory $curlFactory,
        private readonly WriterInterface $writer,
        private readonly EncryptorInterface $encryptor,
        private readonly ReinitableConfigInterface $reinitableConfig,
        private readonly FlagManager $flagManager,
        private readonly ProductMetadataInterface $productMetadata,
        private readonly ModuleVersion $moduleVersion,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * True when there is no key, or this store registered the key itself for another base URL: a staging copy of a
     * production database must not report as production. A key typed in by an admin is never replaced.
     */
    public function needed(string $key, string $baseUrl): bool
    {
        if ($key === '') {
            return true;
        }
        $registered = $this->flagManager->getFlagData(self::FLAG_REGISTERED_FOR);
        return is_array($registered)
            && hash_equals((string)($registered['key_hash'] ?? ''), self::keyHash($key))
            && ($registered['base_url'] ?? '') !== $baseUrl;
    }

    private static function keyHash(string $key): string
    {
        return hash('sha256', 'registered|' . $key);
    }

    /**
     * @return array{key?: string, error?: string, status?: int}
     */
    public function register(string $endpoint, string $baseUrl): array
    {
        $key = bin2hex(random_bytes(32));
        $body = (string)json_encode([
            'schema' => 1,
            'register' => [
                'key' => $key,
                'base_url' => $baseUrl,
                'module_version' => $this->moduleVersion->installed(),
                'magento' => $this->productMetadata->getEdition() . ' ' . $this->productMetadata->getVersion(),
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $curl = $this->curlFactory->create();
        $curl->setTimeout(15);
        $curl->setHeaders([
            'Content-Type' => 'application/json',
            self::HEADER => '1',
            'X-Scandiweb-Signature' => ReplySignature::sign($body, $key),
        ]);
        try {
            $curl->post($endpoint, $body);
        } catch (\Throwable $e) {
            $this->logger->warning('MCP telemetry registration failed: ' . $e->getMessage());
            return ['error' => 'unreachable'];
        }
        $status = (int)$curl->getStatus();
        $reply = (string)$curl->getBody();
        if ($status < 200 || $status >= 300) {
            return ['error' => 'registration refused', 'status' => $status];
        }
        if (!ReplySignature::verify($reply, $key, $curl->getHeaders())
            || (json_decode($reply, true)['registered'] ?? false) !== true) {
            return ['error' => 'registration reply not signed', 'status' => $status];
        }
        $this->writer->save(self::KEY_PATH, $this->encryptor->encrypt($key));
        $this->flagManager->saveFlag(self::FLAG_REGISTERED_FOR, ['base_url' => $baseUrl, 'key_hash' => self::keyHash($key)]);
        $this->reinitableConfig->reinit();
        return ['key' => $key, 'status' => $status];
    }
}
