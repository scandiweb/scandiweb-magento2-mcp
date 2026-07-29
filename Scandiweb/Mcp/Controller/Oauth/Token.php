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
use Scandiweb\Mcp\Service\AccessTokenIssuer;
use Scandiweb\Mcp\Service\OAuthStorage;

/**
 * POST /mcp/oauth/token — authorization_code grant with PKCE. Exchanges a code for
 * a Magento admin access token (which then authenticates via the same Bearer path).
 */
class Token implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private RequestInterface $request,
        private JsonFactory $jsonFactory,
        private OAuthStorage $storage,
        private AccessTokenIssuer $tokenIssuer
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

        if ($this->request->getParam('grant_type') !== 'authorization_code') {
            return $this->err($result, 'unsupported_grant_type', 'Only authorization_code is supported.');
        }

        $code = (string)$this->request->getParam('code');
        $row  = $code !== '' ? $this->storage->consumeAuthCode($code) : null;
        if ($row === null) {
            return $this->err($result, 'invalid_grant', 'Unknown or already-used authorization code.');
        }
        if ((int)$row['expires_at'] < time()) {
            return $this->err($result, 'invalid_grant', 'Authorization code has expired.');
        }
        if ((string)$row['client_id'] !== (string)$this->request->getParam('client_id')) {
            return $this->err($result, 'invalid_grant', 'client_id mismatch.');
        }
        if ((string)$row['redirect_uri'] !== (string)$this->request->getParam('redirect_uri')) {
            return $this->err($result, 'invalid_grant', 'redirect_uri mismatch.');
        }
        if (!$this->verifyPkce((string)($row['code_challenge'] ?? ''), (string)$this->request->getParam('code_verifier'))) {
            return $this->err($result, 'invalid_grant', 'PKCE verification failed.');
        }

        $accessToken = $this->tokenIssuer->issueForAdmin((int)$row['admin_id']);

        $data = [
            'access_token' => $accessToken,
            'token_type'   => 'Bearer',
            'expires_in'   => $this->jwtExpiresIn($accessToken),
        ];
        if (!empty($row['scope'])) {
            $data['scope'] = $row['scope'];
        }

        return $result->setData($data);
    }

    /**
     * Read the real remaining lifetime from the minted token's `exp` claim, so
     * expires_in always matches Magento's issued admin token.
     */
    private function jwtExpiresIn(string $jwt): int
    {
        $parts = explode('.', $jwt);
        if (count($parts) < 2) {
            return 3600;
        }
        $payload = json_decode((string)base64_decode(strtr($parts[1], '-_', '+/')), true);
        $exp     = is_array($payload) ? (int)($payload['exp'] ?? 0) : 0;

        return $exp > time() ? $exp - time() : 3600;
    }

    private function verifyPkce(string $challenge, string $verifier): bool
    {
        if ($challenge === '') {
            return true; // no PKCE requested at authorize time
        }
        if ($verifier === '') {
            return false;
        }
        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return hash_equals($challenge, $computed);
    }

    private function err(ResultInterface $result, string $error, string $description): ResultInterface
    {
        return $result->setHttpResponseCode(400)->setData(['error' => $error, 'error_description' => $description]);
    }
}
