<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\OAuth;

use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\OAuth\AuthCodeService;
use Scandiweb\Mcp\Model\OAuth\ClientBook;
use Scandiweb\Mcp\Model\OAuth\Pkce;
use Scandiweb\Mcp\Model\RateLimiter;
use Scandiweb\Mcp\Model\Token\AdminUserChecker;
use Scandiweb\Mcp\Model\Token\TokenService;

class Token implements HttpPostActionInterface, CsrfAwareActionInterface
{
    /** Failures only: AI apps reach every store user from the same few addresses. */
    private const FAILURES_PER_MINUTE = 60;

    public function __construct(
        private readonly RequestInterface $request,
        private readonly JsonFactory $jsonFactory,
        private readonly AuthCodeService $authCodes,
        private readonly ClientBook $clients,
        private readonly TokenService $tokens,
        private readonly Pkce $pkce,
        private readonly AdminUserChecker $adminUserChecker,
        private readonly Config $config,
        private readonly RateLimiter $rateLimiter,
        private readonly RemoteAddress $remoteAddress
    ) {
    }

    public function execute(): Json
    {
        if (!$this->config->isServerEnabled()) {
            return $this->error('invalid_request', 'The AI connector is disabled.', 404);
        }
        if ($wait = $this->rateLimiter->wait($this->bucket(), self::FAILURES_PER_MINUTE)) {
            return $this->error('temporarily_unavailable', 'Too many failed requests; try again in a minute.', 429)
                ->setHeader('Retry-After', (string)$wait, true);
        }
        [$basicId, $basicSecret] = $this->basicCredentials();
        $client = $this->clients->get($basicId ?? $this->param('client_id'));
        $clientId = $client['client_id'] ?? '';
        if ($client === null || $client['revoked'] === 1) {
            return $this->error('invalid_client', 'Unknown or revoked client.', 401);
        }
        // Confidential clients (Copilot Studio and other server-side apps) prove themselves with their secret as well as PKCE.
        if ($client['confidential'] && !$this->clients->verifySecret($client, $basicSecret ?? $this->param('client_secret'))) {
            return $this->error('invalid_client', 'Client authentication failed.', 401);
        }

        return match ($this->param('grant_type')) {
            'authorization_code' => $this->authorizationCode($clientId),
            'refresh_token' => $this->refreshToken($clientId, $client['allowed_scopes']),
            default => $this->error('unsupported_grant_type', 'Use authorization_code or refresh_token.'),
        };
    }

    private function authorizationCode(string $clientId): Json
    {
        $row = $this->authCodes->consume($this->param('code'));
        if ($row === null
            || !hash_equals((string)$row['client_id'], $clientId)
            || !hash_equals((string)$row['redirect_uri'], $this->param('redirect_uri'))
            || !$this->pkce->verifyS256($this->param('code_verifier'), (string)$row['code_challenge'])
        ) {
            return $this->error('invalid_grant', 'The authorization code is invalid, expired, already used, or the PKCE verifier does not match.');
        }
        if (!$this->adminUserChecker->isActive((int)$row['admin_user_id'])) {
            return $this->error('invalid_grant', 'The admin user is no longer active.');
        }
        return $this->ok($this->tokens->issue($clientId, (int)$row['admin_user_id'], (string)$row['scope']));
    }

    private function refreshToken(string $clientId, array $allowedScopes): Json
    {
        $issued = $this->tokens->refresh($this->param('refresh_token'), $clientId, $allowedScopes);
        return $issued === null
            ? $this->error('invalid_grant', 'The refresh token is invalid, expired or already used.')
            : $this->ok($issued);
    }

    /**
     * client_secret_basic: "Basic base64(urlencode(id):urlencode(secret))".
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function basicCredentials(): array
    {
        $header = (string)$this->request->getHeader('Authorization');
        if (stripos($header, 'Basic ') !== 0) {
            return [null, null];
        }
        $decoded = base64_decode(substr($header, 6), true);
        if ($decoded === false || !str_contains($decoded, ':')) {
            return [null, null];
        }
        [$id, $secret] = explode(':', $decoded, 2);
        return [urldecode($id), urldecode($secret)];
    }

    private function param(string $key): string
    {
        $value = $this->request->getPost($key);
        return is_string($value) ? trim($value) : '';
    }

    private function ok(array $data): Json
    {
        return $this->jsonFactory->create()
            ->setHeader('Cache-Control', 'no-store', true)
            ->setHeader('Pragma', 'no-cache', true)
            ->setData($data);
    }

    private function bucket(): string
    {
        return 'oauth-token:' . $this->remoteAddress->getRemoteAddress();
    }

    private function error(string $error, string $description, int $status = 400): Json
    {
        if (in_array($status, [400, 401], true)) {
            $this->rateLimiter->hit($this->bucket(), self::FAILURES_PER_MINUTE);
        }
        return $this->jsonFactory->create()
            ->setHttpResponseCode($status)
            ->setHeader('Cache-Control', 'no-store', true)
            ->setData(['error' => $error, 'error_description' => $description]);
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        // OAuth token endpoint: called server-to-server by the AI client, authenticated by code + PKCE.
        return true;
    }
}
