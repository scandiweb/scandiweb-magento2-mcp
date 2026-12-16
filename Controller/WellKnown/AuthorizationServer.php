<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\WellKnown;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\OAuth\Urls;

class AuthorizationServer implements HttpGetActionInterface
{
    public function __construct(
        private readonly JsonFactory $jsonFactory,
        private readonly Urls $urls,
        private readonly Config $config
    ) {
    }

    public function execute(): Json
    {
        $result = $this->jsonFactory->create();
        if (!$this->config->isServerEnabled()) {
            return $result->setHttpResponseCode(404)->setData(['error' => 'not_found']);
        }
        return $result->setHeader('Cache-Control', 'public, max-age=300', true)->setData([
            'issuer' => $this->urls->getIssuer(),
            'authorization_endpoint' => $this->urls->getAuthorizationEndpoint(),
            'token_endpoint' => $this->urls->getTokenEndpoint(),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'scopes_supported' => Urls::SCOPES,
            'authorization_response_iss_parameter_supported' => true,
            'client_id_metadata_document_supported' => $this->config->isCimdEnabled(),
        ] + ($this->config->isDcrEnabled() ? ['registration_endpoint' => $this->urls->getRegistrationEndpoint()] : []));
    }
}
