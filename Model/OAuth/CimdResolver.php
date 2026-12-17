<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\OAuth;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\HTTP\Client\CurlFactory;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Config;

/**
 * Client ID Metadata Documents: the client_id is an https URL of a JSON document describing the client.
 * Off by default (it widens consent phishing); only allow-listed hosts, https, no redirects, small bodies.
 */
class CimdResolver
{
    private const MAX_BYTES = 65536;
    private const CACHE_TTL = 3600;

    public function __construct(
        private readonly Config $config,
        private readonly CurlFactory $curlFactory,
        private readonly CacheInterface $cache,
        private readonly RedirectMatcher $redirectMatcher,
        private readonly LoggerInterface $logger
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->config->isCimdEnabled();
    }

    public function isCimdId(string $clientId): bool
    {
        return str_starts_with($clientId, 'https://');
    }

    /**
     * Short stable id stored in our tables (client_id columns are 64 chars).
     */
    public static function localId(string $url): string
    {
        return 'cimd-' . sha1($url);
    }

    /**
     * @return array{name: string, redirect_uris: string[]}|null
     */
    public function fetch(string $url): ?array
    {
        if (!$this->config->isCimdEnabled() || !$this->hostAllowed($url)) {
            return null;
        }
        $key = 'scandiweb_mcp_cimd_' . sha1($url);
        if ($cached = $this->cache->load($key)) {
            return json_decode($cached, true) ?: null;
        }
        try {
            $curl = $this->curlFactory->create();
            $curl->setTimeout(5);
            $curl->setOption(CURLOPT_FOLLOWLOCATION, false);
            $curl->setOption(CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
            $curl->addHeader('Accept', 'application/json');
            $curl->get($url);
        } catch (\Throwable $e) {
            $this->logger->warning('CIMD fetch failed for ' . $url . ': ' . $e->getMessage());
            return null;
        }
        $body = (string)$curl->getBody();
        if ((int)$curl->getStatus() !== 200 || strlen($body) > self::MAX_BYTES) {
            return null;
        }
        $doc = json_decode($body, true);
        if (!is_array($doc) || ($doc['client_id'] ?? null) !== $url || !is_array($doc['redirect_uris'] ?? null)) {
            return null;
        }
        $redirects = [];
        foreach ($doc['redirect_uris'] as $uri) {
            if (is_string($uri) && $this->redirectMatcher->validateForRegistration($uri) === null) {
                $redirects[] = $uri;
            }
        }
        if (!$redirects) {
            return null;
        }
        $client = [
            'name' => mb_substr(trim((string)($doc['client_name'] ?? parse_url($url, PHP_URL_HOST))), 0, 200),
            'redirect_uris' => array_slice($redirects, 0, 10),
        ];
        $this->cache->save((string)json_encode($client), $key, [], self::CACHE_TTL);
        return $client;
    }

    private function hostAllowed(string $url): bool
    {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['port'])) {
            return false;
        }
        $host = strtolower($parts['host']);
        foreach ($this->config->getCimdHosts() as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                return true;
            }
        }
        return false;
    }
}
