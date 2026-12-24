<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Connect;

use Magento\Framework\HTTP\Client\CurlFactory;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\OAuth\Urls;

/**
 * Calls the addresses an AI app needs, without a login, and names what stands in front of Magento (password page, firewall, redirect).
 * No probe changes anything: each one is a request the connector refuses or a public document.
 */
class ConnectionCheck
{
    public const OK = 'ok';
    public const UNREACHABLE = 'unreachable';
    private const TIMEOUT = 10;
    private const METADATA = 'metadata';
    private const SERVER_METADATA = 'server_metadata';
    private const AUTHORIZE = 'authorize';
    private const TOKEN = 'token';
    private const REGISTER = 'register';
    private const MCP = 'mcp';
    private const FOLDERS = ['/.well-known/', '/scandiweb_mcp/', '/rest/V1/mcp'];

    public function __construct(
        private readonly Urls $urls,
        private readonly Config $config,
        private readonly CurlFactory $curlFactory
    ) {
    }

    /** @return array<int, array{path: string, cause: string, detail: string}> */
    public function run(): array
    {
        $issuer = $this->urls->getIssuer();
        $results = [];
        foreach ($this->probes($issuer) as $kind => [$method, $url, $body, $headers]) {
            $path = substr($url, strlen($issuer));
            $curl = $this->curlFactory->create();
            $curl->setTimeout(self::TIMEOUT);
            $curl->setOption(CURLOPT_FOLLOWLOCATION, false);
            $curl->setHeaders($headers + ['Accept' => 'application/json, */*;q=0.8', 'User-Agent' => 'Scandiweb-AI-Connector-Check']);
            try {
                $method === 'POST' ? $curl->post($url, $body) : $curl->get($url);
            } catch (\Throwable $e) {
                // The other addresses are on the same host: no point in waiting for each timeout.
                $results[] = ['path' => $path, 'cause' => self::UNREACHABLE, 'detail' => $e->getMessage()];
                return $results;
            }
            [$cause, $detail] = self::judge($kind, $issuer, (int)$curl->getStatus(), (array)$curl->getHeaders(), (string)$curl->getBody());
            $results[] = ['path' => $path, 'cause' => $cause, 'detail' => $detail];
        }
        return $results;
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: array<string, string>}> */
    private function probes(string $issuer): array
    {
        $json = ['Content-Type' => 'application/json'];
        $probes = [
            self::METADATA => ['GET', $this->urls->getProtectedResourceMetadataUrl(), '', []],
            self::SERVER_METADATA => ['GET', $issuer . '/.well-known/oauth-authorization-server', '', []],
            self::AUTHORIZE => ['GET', $this->urls->getAuthorizationEndpoint(), '', ['Accept' => 'text/html,*/*;q=0.8']],
            self::TOKEN => ['POST', $this->urls->getTokenEndpoint(), 'grant_type=check', ['Content-Type' => 'application/x-www-form-urlencoded']],
        ];
        if ($this->config->isDcrEnabled()) {
            // Not a JSON object, so it is refused before anything is registered.
            $probes[self::REGISTER] = ['POST', $this->urls->getRegistrationEndpoint(), '""', $json];
        }
        // An invalid token: the answer shows whether the Authorization header arrives.
        $probes[self::MCP] = ['POST', $this->urls->getResource(), '{}', $json + ['Authorization' => 'Bearer connection-check']];
        return $probes;
    }

    /** @return array{0: string, 1: string} cause and detail */
    public static function judge(string $kind, string $issuer, int $status, array $headers, string $body): array
    {
        $headers = array_change_key_case($headers, CASE_LOWER);
        $header = static fn(string $name): string => is_array($headers[$name] ?? '') ? implode(', ', $headers[$name]) : (string)($headers[$name] ?? '');
        $json = json_decode($body, true);
        $json = is_array($json) ? $json : [];
        $authenticate = $header('www-authenticate');
        if ($kind === self::MCP && $status === 401 && str_contains($authenticate, 'resource_metadata')) {
            return str_contains($authenticate, 'invalid_token') ? [self::OK, ''] : ['header', ''];
        }
        $ours = match ($kind) {
            self::METADATA => $status === 200 && isset($json['resource']),
            self::SERVER_METADATA => $status === 200 && isset($json['issuer']),
            self::AUTHORIZE => $status === 400 && str_contains($body, '<title>Authorization error</title>'),
            self::TOKEN => ($json['error'] ?? '') === 'invalid_client',
            self::REGISTER => ($json['error'] ?? '') === 'invalid_client_metadata',
            default => false,
        };
        if ($ours) {
            $address = $kind === self::METADATA ? $json['resource'] : ($kind === self::SERVER_METADATA ? $json['issuer'] : $issuer);
            $expected = $kind === self::METADATA ? $issuer . '/rest/V1/mcp' : $issuer;
            return $address === $expected ? [self::OK, ''] : ['mismatch', is_string($address) ? $address : ''];
        }
        if ($status >= 300 && $status < 400) {
            return ['redirect', $header('location')];
        }
        if (strtolower($header('cf-mitigated')) === 'challenge' || preg_match('/<title>\s*Just a moment|captcha/i', $body)) {
            return ['challenge', ''];
        }
        if (stripos($authenticate, 'basic') === 0 || (in_array($status, [401, 403], true) && preg_match('/<input[^>]+type=["\']?password/i', $body))) {
            return ['password', ''];
        }
        if (in_array($status, [401, 403, 405, 406, 429], true)) {
            return ['refused', (string)$status];
        }
        if ($status === 404 && in_array($kind, [self::METADATA, self::SERVER_METADATA], true)) {
            return ['static', ''];
        }
        return [$status >= 500 ? 'server' : 'other', (string)$status];
    }

    /**
     * @param array<int, array{path: string, cause: string, detail: string}> $results
     * @return array<int, array{ok: bool, text: string}> one message per cause, not per address
     */
    public static function messages(array $results, string $issuer): array
    {
        $groups = [];
        foreach ($results as $r) {
            if ($r['cause'] !== self::OK) {
                $groups[$r['cause'] . '|' . $r['detail']][] = $r;
            }
        }
        $messages = [];
        foreach ($groups as $group) {
            $paths = array_column($group, 'path');
            $messages[] = ['ok' => false, 'text' => self::text($group[0]['cause'], $group[0]['detail'], implode(', ', $paths), implode(', ', self::folders($paths)), $issuer)];
        }
        $host = (string)parse_url($issuer, PHP_URL_HOST);
        if (self::isLocalName($host)) {
            $messages[] = ['ok' => false, 'text' => (string)__('%1 is a local address. Claude and ChatGPT connect from the internet and need a public https address.', $host)];
        }
        if (!$messages) {
            $messages[] = ['ok' => true, 'text' => (string)__('All %1 addresses AI apps need answer correctly. This check runs from the store\'s own server, so a firewall rule that blocks only outside visitors or AI apps does not show here.', count($results))];
        }
        return $messages;
    }

    private static function text(string $cause, string $detail, string $paths, string $folders, string $issuer): string
    {
        return (string)match ($cause) {
            'password' => __('A password page blocks %1. AI apps cannot type that password. Ask your hosting to open %2 without it (on ReadyMage: Portal → Access → Password Protection → Public paths). The connector still asks for the Magento admin login.', $paths, $folders),
            'challenge' => __('A bot check (CAPTCHA or browser challenge) blocks %1. AI apps cannot pass it. Exclude %2 from it in your CDN or firewall.', $paths, $folders),
            'refused' => __('Something in front of Magento refuses %1 (HTTP %2), usually a firewall, CDN or IP allowlist. Let %3 through.', $paths, $detail, $folders),
            'redirect' => __('%1 is redirected to %2. Exclude %3 from redirects (country store, www or https rules), or correct the store\'s secure base URL.', $paths, $detail !== '' ? $detail : __('another address'), $folders),
            'static' => __('%1 answers "not found". The web server probably serves /.well-known/ as plain files: add the nginx rule from the README, section "Web server: /.well-known".', $paths),
            'header' => __('The Authorization header does not reach Magento on %1, so a connected AI app would be treated as signed out. Let the web server or CDN pass this header on.', $paths),
            'mismatch' => __('%1 names another address (%2) than this store\'s %3. Check the secure base URL, and clear the CDN cache.', $paths, $detail, $issuer),
            'server' => __('%1 answers with a server error (HTTP %2). Check maintenance mode and the Magento logs.', $paths, $detail),
            self::UNREACHABLE => __('The store could not call its own address %1 (%2). This can be a limit of the server\'s own network. Open the address in a browser: it must show JSON.', $issuer . $paths, $detail),
            default => __('Another page answers on %1 (HTTP %2). Make sure %3 reaches Magento unchanged.', $paths, $detail, $folders),
        };
    }

    /** @param string[] $paths */
    private static function folders(array $paths): array
    {
        return array_values(array_filter(
            self::FOLDERS,
            static fn(string $folder): bool => (bool)array_filter($paths, static fn(string $path): bool => str_starts_with($path, $folder))
        ));
    }

    private static function isLocalName(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }
        return !str_contains($host, '.') || (bool)preg_match('/\.(local|localhost|test|internal)$/i', $host);
    }
}
