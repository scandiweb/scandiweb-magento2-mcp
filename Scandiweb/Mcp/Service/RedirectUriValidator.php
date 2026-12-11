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

use Scandiweb\Mcp\Model\Config;

/**
 * Decides where an authorization code may be sent.
 *
 * A redirect URI is accepted only when it is
 *  - https on a host from the admin-configured allowlist, or
 *  - http/https on a loopback host (localhost, 127.0.0.1, [::1]), when loopback
 *    redirects are enabled (CLI clients that listen on the user's own machine).
 * Everything else is rejected: other schemes, credentials in the URI, fragments,
 * and any character a browser and PHP could parse differently.
 *
 * The same check runs at registration and again at authorization, so removing a
 * host from the allowlist also stops clients that registered with it earlier.
 */
class RedirectUriValidator
{
    public const MAX_URIS   = 5;
    public const MAX_LENGTH = 512;

    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    public function __construct(private Config $config)
    {
    }

    /**
     * Validate the redirect_uris of a registration request.
     *
     * @param mixed $uris
     * @return string|null error description, or null when every URI is acceptable
     */
    public function validateList($uris): ?string
    {
        if (!is_array($uris) || $uris === []) {
            return 'redirect_uris is required.';
        }
        if (count($uris) > self::MAX_URIS) {
            return sprintf('At most %d redirect_uris are allowed.', self::MAX_URIS);
        }
        foreach ($uris as $uri) {
            if (!is_string($uri)) {
                return 'Each redirect_uri must be a string.';
            }
            $error = $this->validate($uri);
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    public function isAllowed(string $uri): bool
    {
        return $this->validate($uri) === null;
    }

    /**
     * @return string|null error description, or null when the URI is acceptable
     */
    public function validate(string $uri): ?string
    {
        if ($uri === '' || strlen($uri) > self::MAX_LENGTH) {
            return sprintf('redirect_uri must be 1-%d characters long.', self::MAX_LENGTH);
        }
        // Printable ASCII only, no backslash: browsers treat "\" as "/", PHP does not.
        // \A...\z, not ^...$: "$" would let a trailing newline through.
        if (!preg_match('/\A[\x21-\x7E]+\z/', $uri) || str_contains($uri, '\\')) {
            return 'redirect_uri contains characters that are not allowed.';
        }

        $parts = parse_url($uri);
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            return 'redirect_uri must be an absolute URL.';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'redirect_uri must not contain credentials.';
        }
        if (isset($parts['fragment']) || str_contains($uri, '#')) {
            return 'redirect_uri must not contain a fragment.';
        }

        $scheme = strtolower($parts['scheme']);
        $host   = $this->normaliseHost($parts['host']);

        if (in_array($host, self::LOOPBACK_HOSTS, true)) {
            if (!in_array($scheme, ['http', 'https'], true)) {
                return 'redirect_uri must use http or https.';
            }

            return $this->config->isLoopbackRedirectAllowed()
                ? null
                : 'Loopback redirect URIs are not allowed on this server.';
        }

        if ($scheme !== 'https') {
            return 'redirect_uri must use https (http is accepted for localhost only).';
        }
        if (!preg_match('/\A[a-z0-9]([a-z0-9.-]*[a-z0-9])?\z/', $host)) {
            return 'redirect_uri host is not valid.';
        }
        if (!$this->isHostAllowlisted($host)) {
            return sprintf('redirect_uri host "%s" is not on this server\'s allowlist.', $host);
        }

        return null;
    }

    /**
     * Host of a redirect URI for display on the consent screen ('' if unparsable).
     */
    public function getHost(string $uri): string
    {
        $host = parse_url($uri, PHP_URL_HOST);

        return is_string($host) ? $this->normaliseHost($host) : '';
    }

    public function isLoopback(string $uri): bool
    {
        return in_array($this->getHost($uri), self::LOOPBACK_HOSTS, true);
    }

    private function isHostAllowlisted(string $host): bool
    {
        foreach ($this->config->getAllowedRedirectHosts() as $allowed) {
            $allowed = rtrim($allowed, '.');
            if ($allowed === '') {
                continue;
            }
            if (str_starts_with($allowed, '*.')) {
                $suffix = substr($allowed, 1); // ".example.com"
                if (strlen($host) > strlen($suffix) && str_ends_with($host, $suffix)) {
                    return true;
                }
                continue;
            }
            if ($host === $allowed) {
                return true;
            }
        }

        return false;
    }

    private function normaliseHost(string $host): string
    {
        return rtrim(strtolower($host), '.');
    }
}
