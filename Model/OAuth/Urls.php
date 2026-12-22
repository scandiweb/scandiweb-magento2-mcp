<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\OAuth;

use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

class Urls
{
    public const SCOPES = ['mcp:read', 'mcp:write'];

    public function __construct(private readonly StoreManagerInterface $storeManager)
    {
    }

    public function getIssuer(): string
    {
        // Always the secure base URL: without it the issuer follows the request's own https detection, which can differ
        // between the admin (authorize, iss) and the storefront (discovery) behind a CDN, and clients reject a mismatched iss.
        return rtrim($this->storeManager->getDefaultStoreView()->getBaseUrl(UrlInterface::URL_TYPE_WEB, true), '/');
    }

    public function getResource(): string
    {
        return $this->getIssuer() . '/rest/V1/mcp';
    }

    public function getAuthorizationEndpoint(): string
    {
        return $this->getIssuer() . '/scandiweb_mcp/oauth/authorize';
    }

    public function getTokenEndpoint(): string
    {
        return $this->getIssuer() . '/scandiweb_mcp/oauth/token';
    }

    public function getRegistrationEndpoint(): string
    {
        return $this->getIssuer() . '/scandiweb_mcp/oauth/register';
    }

    public function getProtectedResourceMetadataUrl(): string
    {
        return $this->getIssuer() . '/.well-known/oauth-protected-resource';
    }
}
