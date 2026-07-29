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
use Scandiweb\Mcp\Model\ToolPool;

/**
 * Builds the OAuth 2.1 discovery documents (RFC 8414 / RFC 9728). All URLs derive
 * from the store base URL, so the flow works on any host it is served from.
 */
class Discovery
{
    public function __construct(
        private ScopeConfigInterface $scopeConfig,
        private ToolPool $toolPool
    ) {
    }

    public function baseUrl(): string
    {
        $url = $this->scopeConfig->getValue('web/secure/base_url')
            ?: $this->scopeConfig->getValue('web/unsecure/base_url');

        return rtrim((string)$url, '/') . '/';
    }

    /**
     * @return array<string,mixed>
     */
    public function protectedResource(): array
    {
        $base = $this->baseUrl();

        return [
            'resource'                 => $base . 'mcp',
            'authorization_servers'    => [rtrim($base, '/')],
            'bearer_methods_supported' => ['header'],
            'scopes_supported'         => $this->scopes(),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public function authorizationServer(): array
    {
        $base = $this->baseUrl();

        return [
            'issuer'                                => rtrim($base, '/'),
            'authorization_endpoint'                => $base . 'mcp/oauth/authorize',
            'token_endpoint'                        => $base . 'mcp/oauth/token',
            'registration_endpoint'                 => $base . 'mcp/oauth/register',
            'response_types_supported'              => ['code'],
            'response_modes_supported'              => ['query'],
            'grant_types_supported'                 => ['authorization_code'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported'      => ['S256'],
            'scopes_supported'                      => $this->scopes(),
        ];
    }

    /**
     * @return string[]
     */
    private function scopes(): array
    {
        $scopes = ['mcp:tools:*'];
        foreach ($this->toolPool->getTools() as $tool) {
            $scopes[] = 'mcp:tools:' . $tool->getName();
        }

        return $scopes;
    }
}
