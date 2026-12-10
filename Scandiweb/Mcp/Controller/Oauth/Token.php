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
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use Scandiweb\Mcp\Service\AccessTokenStorage;
use Scandiweb\Mcp\Service\EndpointGuard;
use Scandiweb\Mcp\Service\OAuthStorage;
use Scandiweb\Mcp\Service\Pkce;
use Scandiweb\Mcp\Service\RequestLogger;

/**
 * POST /mcp/oauth/token — authorization_code grant with mandatory PKCE (S256).
 * Exchanges a single-use code for an MCP access token: an opaque token that is
 * valid on /mcp only (it is not a Magento admin token and the Web API rejects it).
 */
class Token implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private RequestInterface $request,
        private JsonFactory $jsonFactory,
        private OAuthStorage $storage,
        private AccessTokenStorage $accessTokens,
        private EndpointGuard $guard,
        private Pkce $pkce,
        private RequestLogger $requestLogger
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
        $result->setHeader('Cache-Control', 'no-store', true);
        $result->setHeader('Pragma', 'no-cache', true);

        $status = $this->guard->check();
        if ($status !== null) {
            return $result->setHttpResponseCode($status)->setData([
                'error' => $status === EndpointGuard::STATUS_DISABLED ? 'not_found' : 'access_denied',
            ]);
        }

        if ($this->param('grant_type') !== 'authorization_code') {
            return $this->err($result, 'unsupported_grant_type', 'Only authorization_code is supported.');
        }

        // Redeeming deletes the code, so every failure below also burns it.
        $row = $this->storage->consumeAuthCode($this->param('code'));
        if ($row === null) {
            return $this->err($result, 'invalid_grant', 'Unknown, expired or already-used authorization code.');
        }
        if ((string)$row['client_id'] !== $this->param('client_id')) {
            return $this->err($result, 'invalid_grant', 'client_id mismatch.');
        }
        if ((string)$row['redirect_uri'] !== $this->param('redirect_uri')) {
            return $this->err($result, 'invalid_grant', 'redirect_uri mismatch.');
        }
        if (!$this->pkce->verify(
            (string)($row['code_challenge'] ?? ''),
            (string)($row['code_challenge_method'] ?? ''),
            $this->param('code_verifier')
        )) {
            return $this->err($result, 'invalid_grant', 'PKCE verification failed.');
        }
        if ($this->storage->getClient((string)$row['client_id']) === null) {
            return $this->err($result, 'invalid_client', 'Client is no longer registered.');
        }

        $scope  = isset($row['scope']) && $row['scope'] !== '' ? (string)$row['scope'] : null;
        $issued = $this->accessTokens->issue((int)$row['admin_id'], (string)$row['client_id'], $scope);

        $this->requestLogger->logOAuth('token_issued', [
            'admin_id'  => (int)$row['admin_id'],
            'client_id' => (string)$row['client_id'],
            'ip'        => $this->guard->getClientIp(),
        ]);

        $data = [
            'access_token' => $issued['token'],
            'token_type'   => 'Bearer',
            'expires_in'   => $issued['expires_in'],
        ];
        if ($scope !== null) {
            $data['scope'] = $scope;
        }

        return $result->setData($data);
    }

    private function param(string $name): string
    {
        $value = $this->request->getParam($name);

        return is_scalar($value) ? (string)$value : '';
    }

    private function err(ResultInterface $result, string $error, string $description): ResultInterface
    {
        return $result->setHttpResponseCode(400)->setData(['error' => $error, 'error_description' => $description]);
    }
}
