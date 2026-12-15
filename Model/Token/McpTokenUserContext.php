<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Token;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Webapi\Request;
use Scandiweb\Mcp\Model\Server\RequestProcessor;

/**
 * Lets Magento's own AuthorizationInterface (and every ACL-checking plugin) see the admin
 * behind an MCP token. Ignores anything that is not an smcp_ token, so core contexts keep working.
 *
 * Only on the MCP endpoint: CompositeUserContext serves the whole REST API, and an MCP token must
 * never work as a general admin token there (that would bypass scopes, the write gate and the audit).
 */
class McpTokenUserContext implements UserContextInterface
{
    private bool $resolved = false;
    private ?array $identity = null;

    public function __construct(
        private readonly Request $request,
        private readonly TokenService $tokenService,
        private readonly AdminUserChecker $adminUserChecker
    ) {
    }

    public function getUserId(): ?int
    {
        return $this->getIdentity()['admin_user_id'] ?? null;
    }

    public function getUserType(): ?int
    {
        return $this->getIdentity() ? self::USER_TYPE_ADMIN : null;
    }

    /**
     * @return array{admin_user_id: int, client_id: string, scope: string, token_id: int}|null
     */
    public function getIdentity(): ?array
    {
        if (!$this->resolved) {
            $this->resolved = true;
            $this->identity = $this->resolve();
        }
        return $this->identity;
    }

    private function resolve(): ?array
    {
        if (!str_ends_with(rtrim((string)$this->request->getPathInfo(), '/'), RequestProcessor::PATH)) {
            return null;
        }
        $header = (string)$this->request->getHeader('Authorization');
        if (!preg_match('/^Bearer\s+(' . preg_quote(TokenService::PREFIX, '/') . '\S+)$/i', trim($header), $m)) {
            return null;
        }
        $identity = $this->tokenService->verify($m[1]);
        if ($identity === null || !$this->adminUserChecker->isActive($identity['admin_user_id'])) {
            return null;
        }
        return $identity;
    }
}
