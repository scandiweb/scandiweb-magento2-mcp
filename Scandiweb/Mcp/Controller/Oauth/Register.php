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
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Service\EndpointGuard;
use Scandiweb\Mcp\Service\OAuthStorage;
use Scandiweb\Mcp\Service\RateLimiter;
use Scandiweb\Mcp\Service\RedirectUriValidator;
use Scandiweb\Mcp\Service\RequestLogger;

/**
 * POST /mcp/oauth/register — OAuth 2.0 Dynamic Client Registration (RFC 7591).
 * Registers public (PKCE) clients; no client secret is issued.
 *
 * The endpoint has to be open for MCP clients to self-register, so it is fenced
 * in instead: redirect URIs must be https on an allowlisted host (or loopback),
 * the request body and every stored field are size-limited, registrations are
 * rate-limited per IP, and unauthorized clients are capped and expire.
 */
class Register implements HttpPostActionInterface, CsrfAwareActionInterface
{
    private const MAX_BODY_BYTES      = 16384;
    private const RATE_WINDOW_SECONDS = 3600;

    private const FULL_RETRY_SECONDS = 300;

    public function __construct(
        private Http $request,
        private JsonFactory $jsonFactory,
        private OAuthStorage $storage,
        private EndpointGuard $guard,
        private Config $config,
        private RedirectUriValidator $redirectUriValidator,
        private RateLimiter $rateLimiter,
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

        $status = $this->guard->check();
        if ($status !== null) {
            return $result->setHttpResponseCode($status)->setData([
                'error' => $status === EndpointGuard::STATUS_DISABLED ? 'not_found' : 'access_denied',
            ]);
        }

        $content = (string)$this->request->getContent();
        if (strlen($content) > self::MAX_BODY_BYTES) {
            return $this->invalid($result, 'Registration request is too large.');
        }
        $body = json_decode($content, true);
        if (!is_array($body)) {
            return $this->invalid($result, 'Request body must be a JSON object.');
        }

        $redirectUris = $body['redirect_uris'] ?? null;
        $error        = $this->redirectUriValidator->validateList($redirectUris);
        if ($error !== null) {
            return $result->setHttpResponseCode(400)->setData([
                'error'             => 'invalid_redirect_uri',
                'error_description' => $error,
            ]);
        }

        $clientName = $body['client_name'] ?? null;
        if ($clientName !== null && !is_string($clientName)) {
            return $this->invalid($result, 'client_name must be a string.');
        }

        $ip = $this->guard->getClientIp();
        if (!$this->rateLimiter->attempt(
            'oauth_register',
            (string)$ip,
            $this->config->getRegistrationRateLimit(),
            self::RATE_WINDOW_SECONDS
        )) {
            $this->requestLogger->logOAuth('register_rate_limited', ['ip' => $ip]);
            $result->setHeader('Retry-After', (string)self::RATE_WINDOW_SECONDS, true);

            return $result->setHttpResponseCode(429)->setData([
                'error'             => 'too_many_requests',
                'error_description' => 'Too many client registrations from this address. Try again later.',
            ]);
        }

        $redirectUris = array_values($redirectUris);
        $client       = $this->storage->createClient($clientName, $redirectUris);
        if ($client === null) {
            $this->requestLogger->logOAuth('register_refused_full', ['ip' => $ip]);
            $result->setHeader('Retry-After', (string)self::FULL_RETRY_SECONDS, true);

            return $result->setHttpResponseCode(503)->setData([
                'error'             => 'temporarily_unavailable',
                'error_description' => 'Too many client registrations are waiting for approval. Try again later.',
            ]);
        }

        $this->requestLogger->logOAuth('client_registered', [
            'client_id'     => $client['client_id'],
            'client_name'   => $client['client_name'],
            'redirect_uris' => $redirectUris,
            'ip'            => $ip,
        ]);

        return $result->setHttpResponseCode(201)->setData([
            'client_id'                  => $client['client_id'],
            'client_id_issued_at'        => time(),
            'redirect_uris'              => $redirectUris,
            'grant_types'                => ['authorization_code'],
            'response_types'             => ['code'],
            'token_endpoint_auth_method' => 'none',
            'client_name'                => $client['client_name'],
        ]);
    }

    private function invalid(ResultInterface $result, string $description): ResultInterface
    {
        return $result->setHttpResponseCode(400)->setData([
            'error'             => 'invalid_client_metadata',
            'error_description' => $description,
        ]);
    }
}
