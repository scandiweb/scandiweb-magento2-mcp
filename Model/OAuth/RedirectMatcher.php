<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\OAuth;

class RedirectMatcher
{
    private const LOOPBACK = ['localhost', '127.0.0.1', '[::1]'];

    /**
     * @param string[] $allowed
     */
    public function matches(string $uri, array $allowed): bool
    {
        if ($uri === '') {
            return false;
        }
        foreach ($allowed as $candidate) {
            if (hash_equals((string)$candidate, $uri)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return string|null error, or null when the URI may be registered
     */
    public function validateForRegistration(string $uri): ?string
    {
        $parts = parse_url($uri);
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            return 'Redirect URI must be an absolute URL.';
        }
        if (isset($parts['fragment'])) {
            return 'Redirect URI must not contain a fragment.';
        }
        $host = strtolower($parts['host']);
        if ($parts['scheme'] === 'https') {
            return null;
        }
        if ($parts['scheme'] === 'http' && in_array($host, self::LOOPBACK, true)) {
            return null;
        }
        return 'Redirect URI must use https (plain http is allowed for localhost only).';
    }
}
