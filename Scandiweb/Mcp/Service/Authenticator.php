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
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Integration\Api\UserTokenReaderInterface;
use Magento\Integration\Api\UserTokenValidatorInterface;
use Magento\User\Model\UserFactory;
use Scandiweb\Mcp\Api\AuthContextInterface;

/**
 * Authenticates MCP requests and carries the resolved admin identity.
 *
 * Bearer auth reuses Magento's own admin access tokens (created by
 * Magento\Integration — e.g. POST /V1/integration/admin/token). Validation goes
 * through Magento's UserTokenReader + UserTokenValidator, which handle the JWT
 * format, signature, expiry and revocation — so we maintain no token store of our
 * own. OAuth 2.1 (phase 6) mints the same kind of admin token and validates here too.
 */
class Authenticator implements AuthContextInterface
{
    private const XML_ALLOWED_IPS = 'scandiweb_mcp/security/allowed_ips';

    private ?int $adminUserId = null;
    private ?int $adminRoleId = null;
    /** @var string[]|null */
    private ?array $allowedResources = null;

    public function __construct(
        private ScopeConfigInterface $scopeConfig,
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
        $token = $this->extractToken($request);
        if ($token === null) {
            return ['success' => false, 'error' => 'Missing authentication token. Provide an Authorization: Bearer header or ?token= parameter.'];
        }

        try {
            $userToken = $this->userTokenReader->read($token);
            $this->userTokenValidator->validate($userToken); // throws if revoked / expired / invalid
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => 'Invalid or expired access token.'];
        }

        $userContext = $userToken->getUserContext();
        if ((int)$userContext->getUserType() !== UserContextInterface::USER_TYPE_ADMIN) {
            return ['success' => false, 'error' => 'Token is not an admin token.'];
        }

        $adminId = (int)$userContext->getUserId();
        $user    = $this->userFactory->create()->load($adminId);
        if (!$user->getId() || !$user->getIsActive()) {
            return ['success' => false, 'error' => 'Admin user is missing or inactive.'];
        }

        $this->adminUserId = $adminId;
        $this->adminRoleId = $user->getRole() ? (int)$user->getRole()->getId() : null;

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

    public function isIpAllowed(?string $ip): bool
    {
        $raw  = (string)$this->scopeConfig->getValue(self::XML_ALLOWED_IPS);
        $list = array_filter(array_map('trim', preg_split('/[\r\n,]+/', $raw) ?: []));
        if ($list === []) {
            return true;
        }

        return $ip !== null && in_array($ip, $list, true);
    }

    private function extractToken(RequestInterface $request): ?string
    {
        $header = $request->getHeader('Authorization')
            ?: ($_SERVER['HTTP_AUTHORIZATION']
                ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
                ?? $_SERVER['REDIRECT_REDIRECT_HTTP_AUTHORIZATION']
                ?? '');

        if ($header && preg_match('/^Bearer\s+(.+)$/i', (string)$header, $m)) {
            return trim($m[1]);
        }

        $param = $request->getParam('token');

        return $param ? (string)$param : null;
    }
}
