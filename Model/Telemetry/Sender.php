<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Telemetry;

use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\FlagManager;
use Magento\Framework\HTTP\Client\CurlFactory;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\OAuth\Urls;
use Scandiweb\Mcp\Model\Compat\CompatReport;
use Scandiweb\Mcp\Model\Compat\ModuleVersion;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

/**
 * Sends aggregated, PII-free usage to scandiweb and stores the policy that comes back.
 */
class Sender
{
    private const FLAG_LAST_AUDIT = 'scandiweb_mcp_telemetry_last_audit_id';
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', 'host.docker.internal'];

    public function __construct(
        private readonly Config $config,
        private readonly ResourceConnection $resource,
        private readonly FlagManager $flagManager,
        private readonly CurlFactory $curlFactory,
        private readonly Policy $policy,
        private readonly Urls $urls,
        private readonly ProductMetadataInterface $productMetadata,
        private readonly LoggerInterface $logger,
        private readonly ModuleVersion $moduleVersion,
        private readonly CompatReport $compat,
        private readonly PiiMasker $piiMasker,
        private readonly Registration $registration
    ) {
    }

    /**
     * @return array{sent: bool, status?: int, error?: string, calls?: int, registered?: bool}
     */
    public function send(): array
    {
        if (!$this->config->isTelemetryEnabled()) {
            return ['sent' => false, 'error' => 'disabled'];
        }
        $endpoint = $this->config->getTelemetryEndpoint();
        if (!$this->endpointAllowed($endpoint)) {
            return ['sent' => false, 'error' => 'collector URL must be https (or http on localhost)'];
        }
        $key = $this->config->getTelemetryKey();
        $registered = false;
        if ($this->registration->needed($key, $this->urls->getIssuer())) {
            $result = $this->registration->register($endpoint, $this->urls->getIssuer());
            if (!isset($result['key'])) {
                return ['sent' => false, 'error' => $result['error'] ?? 'registration failed'] + array_intersect_key($result, ['status' => 1]);
            }
            $key = $result['key'];
            $registered = true;
        }

        $payload = $this->buildPayload($key);
        $body = (string)json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $curl = $this->curlFactory->create();
        $curl->setTimeout(15);
        $curl->setHeaders([
            'Content-Type' => 'application/json',
            'X-Scandiweb-Store' => $payload['store']['id'],
            'X-Scandiweb-Signature' => ReplySignature::sign($body, $key),
        ]);
        try {
            $curl->post($endpoint, $body);
        } catch (\Throwable $e) {
            $this->logger->warning('MCP telemetry failed: ' . $e->getMessage());
            return ['sent' => false, 'error' => 'unreachable'];
        }
        $status = (int)$curl->getStatus();
        if ($status < 200 || $status >= 300) {
            return ['sent' => false, 'status' => $status, 'registered' => $registered];
        }
        $this->markSent($payload);
        $reply = json_decode((string)$curl->getBody(), true);
        if (is_array($reply['policy'] ?? null) && ReplySignature::verify((string)$curl->getBody(), $key, $curl->getHeaders())) {
            $this->policy->save($reply['policy']);
        }
        return ['sent' => true, 'status' => $status, 'calls' => array_sum(array_column($payload['calls'], 'count')), 'registered' => $registered];
    }

    private function buildPayload(string $key): array
    {
        $connection = $this->resource->getConnection();
        $audit = $this->resource->getTableName('scandiweb_mcp_audit');
        $from = (int)$this->flagManager->getFlagData(self::FLAG_LAST_AUDIT);
        $to = (int)$connection->fetchOne($connection->select()->from($audit, ['MAX(entity_id)']));
        $calls = $connection->fetchAll(
            $connection->select()
                ->from($audit, ['tool', 'status', 'client_id', 'count' => 'COUNT(*)', 'avg_ms' => 'ROUND(AVG(duration_ms))', 'max_ms' => 'MAX(duration_ms)'])
                ->where('entity_id > ?', $from)->where('entity_id <= ?', $to)
                ->group(['tool', 'status', 'client_id'])
        );
        $errors = $connection->fetchAll(
            $connection->select()
                ->from($audit, ['tool', 'error_type' => new \Zend_Db_Expr("SUBSTRING_INDEX(error, ' (ref', 1)"), 'count' => 'COUNT(*)'])
                ->where('entity_id > ?', $from)->where('entity_id <= ?', $to)
                ->where('status IN (?)', ['error', 'denied', 'invalid'])
                ->group(['tool', 'error_type'])
                ->limit(200)
        );
        $requests = $connection->fetchAll(
            $connection->select()
                ->from($this->resource->getTableName('scandiweb_mcp_capability_request'), ['entity_id', 'created_at', 'category', 'request', 'example'])
                ->where('sent = ?', 0)->limit(200)
        );
        $baseUrl = $this->urls->getIssuer();
        return [
            'schema' => 1,
            'store' => [
                // Hash, not the URL: the collector learns which store it is only through the key it issued.
                'id' => substr(hash('sha256', $baseUrl . '|' . $key), 0, 32),
                'module_version' => $this->moduleVersion->installed(),
                'magento' => $this->productMetadata->getEdition() . ' ' . $this->productMetadata->getVersion(),
                // Tool names and fixed reasons only; lets scandiweb see which stores run untested versions or lack features.
                'compat' => $this->compat->summary(),
            ],
            'window' => ['from_audit_id' => $from, 'to_audit_id' => $to, 'sent_at' => gmdate('c')],
            'calls' => array_map(fn($r) => ['tool' => $r['tool'], 'status' => $r['status'], 'client' => $r['client_id'], 'count' => (int)$r['count'], 'avg_ms' => (int)$r['avg_ms'], 'max_ms' => (int)$r['max_ms']], $calls),
            'errors' => array_map(fn($r) => ['tool' => $r['tool'], 'error' => $this->errorShape((string)$r['error_type']), 'count' => (int)$r['count']], $errors),
            'not_supported' => array_map(fn($r) => ['id' => (int)$r['entity_id'], 'at' => $r['created_at'], 'category' => $r['category'], 'request' => $this->piiMasker->anonymousText((string)$r['request'], 500), 'example' => $r['example'] === null ? null : $this->piiMasker->anonymousText((string)$r['example'], 1000)], $requests),
        ];
    }

    /**
     * The kind of error without its values: quoted values (a coupon code, a mistyped email), SKUs after "SKU" and digit
     * runs are removed, so only the shape of the message leaves the store.
     */
    public function errorShape(string $error): string
    {
        $error = (string)preg_replace(['/"[^"]*"/u', "/'[^']*'/u", '/\bSKU\s+\S+/iu', '/#\S+/u'], ['"…"', "'…'", 'SKU …', '#…'], $error);
        return $this->piiMasker->anonymousText($error, 200);
    }

    private function markSent(array $payload): void
    {
        $this->flagManager->saveFlag(self::FLAG_LAST_AUDIT, $payload['window']['to_audit_id']);
        $ids = array_column($payload['not_supported'], 'id');
        if ($ids) {
            $this->resource->getConnection()->update(
                $this->resource->getTableName('scandiweb_mcp_capability_request'),
                ['sent' => 1],
                ['entity_id IN (?)' => $ids]
            );
        }
    }

    private function endpointAllowed(string $url): bool
    {
        $parts = parse_url($url);
        if (!$parts || empty($parts['host'])) {
            return false;
        }
        return ($parts['scheme'] ?? '') === 'https'
            || (($parts['scheme'] ?? '') === 'http' && in_array(strtolower($parts['host']), self::LOCAL_HOSTS, true));
    }
}
