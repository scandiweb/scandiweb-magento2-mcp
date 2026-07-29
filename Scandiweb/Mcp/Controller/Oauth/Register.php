<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\Oauth;

use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use Scandiweb\Mcp\Service\OAuthStorage;

/**
 * POST /mcp/oauth/register — OAuth 2.0 Dynamic Client Registration (RFC 7591).
 * Registers public (PKCE) clients; no client secret is issued.
 */
class Register implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private Http $request,
        private JsonFactory $jsonFactory,
        private OAuthStorage $storage
    ) {
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    public function execute(): ResultInterface
    {
        $result = $this->jsonFactory->create();
        $body   = json_decode((string)$this->request->getContent(), true) ?: [];

        $redirectUris = $body['redirect_uris'] ?? [];
        if (!is_array($redirectUris) || $redirectUris === []) {
            return $result->setHttpResponseCode(400)->setData([
                'error'             => 'invalid_client_metadata',
                'error_description' => 'redirect_uris is required.',
            ]);
        }

        $client = $this->storage->createClient($body['client_name'] ?? null, $redirectUris);

        return $result->setHttpResponseCode(201)->setData([
            'client_id'                  => $client['client_id'],
            'client_id_issued_at'        => time(),
            'redirect_uris'              => array_values($redirectUris),
            'grant_types'                => ['authorization_code'],
            'response_types'             => ['code'],
            'token_endpoint_auth_method' => 'none',
            'client_name'                => $body['client_name'] ?? null,
        ]);
    }
}
