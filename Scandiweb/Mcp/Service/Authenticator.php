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

use Magento\Authorization\Model\Acl\AclRetriever;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Integration\Api\UserTokenReaderInterface;
use Magento\Integration\Api\UserTokenValidatorInterface;
use Magento\User\Model\UserFactory;
use Scandiweb\Mcp\Api\AuthContextInterface;
use Scandiweb\Mcp\Model\Config;

/**
 * Authenticates MCP requests and carries the resolved admin identity.
 *
 * Two kinds of Bearer token are understood, and only in the Authorization header:
 *
 *  - MCP access tokens issued by this server's OAuth flow ({@see AccessTokenStorage}).
 *    They are opaque, valid on /mcp only and revocable from the admin grid.
 *  - Native Magento admin tokens (POST /V1/integration/admin/token), but only when
 *    "Allow Magento Admin Tokens" is switched on. Such a token is a full Web API
 *    credential for the admin's role, so it is an explicit opt-in, off by default.
 *
 * Either way the request then acts as a real, active admin user and every tool
 * call is checked against that user's role ACL.
 */
class Authenticator implements AuthContextInterface
{
    public const METHOD_OAUTH       = 'oauth';
    public const METHOD_ADMIN_TOKEN = 'admin_token';

    private const ERROR_INVALID = 'Invalid or expired access token.';

    private ?int $adminUserId = null;
    private ?int $adminRoleId = null;
    private ?string $clientId = null;
    private ?string $authMethod = null;
    /** @var string[]|null */
    private ?array $allowedResources = null;

    public function __construct(
        private Config $config,
        private AccessTokenStorage $accessTokens,
        private UserTokenReaderInterface $userTokenReader,
        private UserTokenValidatorInterface $userTokenValidator,
        private UserFactory $userFactory,
        private AclRetriever $aclRetriever
    ) {
    }

    /**
     * @return array{success:bool,error?:string}
     */
    public function authenticate(RequestInterface $request): array
    {
        $this->reset();

        $token = $this->extractToken($request);
        if ($token === null) {
            return $this->fail('Missing authentication token. Send an "Authorization: Bearer <token>" header.');
        }

        $tokenRow = null;
        if ($this->accessTokens->isOwnToken($token)) {
            // An MCP token stops working the moment OAuth is switched off.
            $tokenRow = $this->config->isOauthEnabled() ? $this->accessTokens->findActive($token) : null;
            if ($tokenRow === null) {
                return $this->fail(self::ERROR_INVALID);
            }
            $adminId = (int)$tokenRow['admin_id'];
            $method  = self::METHOD_OAUTH;
        } else {
            $adminId = $this->config->isAdminTokenAllowed() ? $this->readAdminToken($token) : null;
            if ($adminId === null) {
                return $this->fail(self::ERROR_INVALID);
            }
            $method = self::METHOD_ADMIN_TOKEN;
        }

        $user = $this->userFactory->create()->load($adminId);
        if (!$user->getId() || !$user->getIsActive()) {
            return $this->fail('Admin user is missing or inactive.');
        }

        $this->adminUserId = $adminId;
        $this->adminRoleId = $user->getRole() ? (int)$user->getRole()->getId() : null;
        $this->authMethod  = $method;
        if ($tokenRow !== null) {
            $this->clientId = (string)$tokenRow['client_id'];
            $this->accessTokens->touch($tokenRow);
        }

        return ['success' => true];
    }

    public function getAdminUserId(): ?int
    {
        return $this->adminUserId;
    }

    public function getAdminRoleId(): ?int
    {
        return $this->adminRoleId;
    }

    /** OAuth client the token was issued to; null for native admin tokens. */
    public function getClientId(): ?string
    {
        return $this->clientId;
    }

    /** One of the METHOD_* constants, or null before authentication. */
    public function getAuthMethod(): ?string
    {
        return $this->authMethod;
    }

    /**
     * Whether the authenticated role may use a tool: it must hold the tool's ACL
     * resource (Scandiweb_Mcp::tools_<name>) or be a super-admin.
     */
    public function canUseTool(string $toolName): bool
    {
        if ($this->adminRoleId === null) {
            return false;
        }
        if ($this->allowedResources === null) {
            try {
                $this->allowedResources = $this->aclRetriever->getAllowedResourcesByRole((string)$this->adminRoleId);
            } catch (\Exception $e) {
                $this->allowedResources = [];
            }
        }

        return in_array('Magento_Backend::all', $this->allowedResources, true)
            || in_array('Scandiweb_Mcp::tools_' . $toolName, $this->allowedResources, true);
    }

    /**
     * Admin user id behind a native Magento admin token, or null when the token is
     * invalid, expired, revoked or not an admin token.
     */
    private function readAdminToken(string $token): ?int
    {
        try {
            $userToken = $this->userTokenReader->read($token);
            $this->userTokenValidator->validate($userToken); // throws if revoked / expired / invalid
        } catch (\Throwable $e) {
            return null;
        }

        $userContext = $userToken->getUserContext();
        if ((int)$userContext->getUserType() !== UserContextInterface::USER_TYPE_ADMIN) {
            return null;
        }

        return (int)$userContext->getUserId();
    }

    /**
     * The Bearer token from the Authorization header. Tokens in the query string
     * are deliberately not accepted: URLs end up in web server, CDN and proxy logs
     * and in browser history.
     */
    private function extractToken(RequestInterface $request): ?string
    {
        $header = $request->getHeader('Authorization')
            ?: ($_SERVER['HTTP_AUTHORIZATION']
                ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
                ?? $_SERVER['REDIRECT_REDIRECT_HTTP_AUTHORIZATION']
                ?? '');

        if ($header && preg_match('/^Bearer\s+(\S+)\s*$/i', (string)$header, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * @return array{success:bool,error:string}
     */
    private function fail(string $error): array
    {
        return ['success' => false, 'error' => $error];
    }

    private function reset(): void
    {
        $this->adminUserId      = null;
        $this->adminRoleId      = null;
        $this->clientId         = null;
        $this->authMethod       = null;
        $this->allowedResources = null;
    }
}
