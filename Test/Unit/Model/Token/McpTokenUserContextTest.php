<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Token;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Webapi\Request;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Token\AdminUserChecker;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Model\Token\TokenService;

class McpTokenUserContextTest extends TestCase
{
    private function context(string $header, ?array $identity, bool $active = true, string $path = '/V1/mcp'): McpTokenUserContext
    {
        $request = $this->createMock(Request::class);
        $request->method('getHeader')->with('Authorization')->willReturn($header);
        $request->method('getPathInfo')->willReturn($path);
        $tokens = $this->createMock(TokenService::class);
        $tokens->method('verify')->willReturn($identity);
        $checker = $this->createMock(AdminUserChecker::class);
        $checker->method('isActive')->willReturn($active);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn(['default' => $this->createMock(StoreInterface::class), 'en' => $this->createMock(StoreInterface::class)]);
        return new McpTokenUserContext($request, $tokens, $checker, $stores);
    }

    private array $identity = ['admin_user_id' => 5, 'client_id' => 'c', 'scope' => 'mcp:read', 'token_id' => 1];

    public function testValidTokenBecomesAdmin(): void
    {
        $context = $this->context('Bearer smcp_abc', $this->identity);

        $this->assertSame(5, $context->getUserId());
        $this->assertSame(UserContextInterface::USER_TYPE_ADMIN, $context->getUserType());
    }

    public function testForeignBearerIsIgnored(): void
    {
        $context = $this->context('Bearer eyJhbGciOi.jwt.sig', $this->identity);

        $this->assertNull($context->getUserId());
        $this->assertNull($context->getUserType());
    }

    public function testInvalidTokenIsIgnored(): void
    {
        $this->assertNull($this->context('Bearer smcp_bad', null)->getUserId());
    }

    public function testInactiveAdminIsRejected(): void
    {
        $this->assertNull($this->context('Bearer smcp_abc', $this->identity, false)->getUserId());
    }

    public function testTokenIsIgnoredOutsideTheMcpEndpoint(): void
    {
        foreach (['/V1/products', '/V1/customers/search', '/default/V1/products/SKU', '/V1/mcpx', '/V1/mcp/extra'] as $path) {
            $context = $this->context('Bearer smcp_abc', $this->identity, true, $path);
            $this->assertNull($context->getUserId(), $path);
            $this->assertNull($context->getUserType(), $path);
        }
    }

    public function testTokenIsIgnoredOnCoreRoutesThatEndWithTheMcpPath(): void
    {
        $paths = ['/V1/products/SOME-SKU/links/V1/mcp', '/default/V1/products/SOME-SKU/links/V1/mcp', '/async/V1/mcp', '/unknown/V1/mcp', '/default/en/V1/mcp'];
        foreach ($paths as $path) {
            $this->assertNull($this->context('Bearer smcp_abc', $this->identity, true, $path)->getUserId(), $path);
        }
    }

    public function testStoreCodePrefixedMcpPathWorks(): void
    {
        foreach (['/default/V1/mcp', '/en/V1/mcp/', '/all/V1/mcp'] as $path) {
            $this->assertSame(5, $this->context('Bearer smcp_abc', $this->identity, true, $path)->getUserId(), $path);
        }
    }

    public function testMissingHeader(): void
    {
        $this->assertNull($this->context('', $this->identity)->getUserType());
    }
}
