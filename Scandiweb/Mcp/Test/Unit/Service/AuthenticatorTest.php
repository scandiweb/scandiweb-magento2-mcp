<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Service;

use Magento\Authorization\Model\Acl\AclRetriever;
use Magento\Authorization\Model\Role;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\Request\Http;
use Magento\Integration\Api\Data\UserToken;
use Magento\Integration\Api\UserTokenReaderInterface;
use Magento\Integration\Api\UserTokenValidatorInterface;
use Magento\User\Model\User;
use Magento\User\Model\UserFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Service\AccessTokenStorage;
use Scandiweb\Mcp\Service\Authenticator;

/**
 * Which tokens /mcp accepts: MCP tokens from the header; native admin tokens only
 * when explicitly enabled; nothing from the query string.
 */
class AuthenticatorTest extends TestCase
{
    /** @var Config&MockObject */
    private $config;

    /** @var AccessTokenStorage&MockObject */
    private $accessTokens;

    /** @var UserTokenReaderInterface&MockObject */
    private $tokenReader;

    /** @var UserTokenValidatorInterface&MockObject */
    private $tokenValidator;

    /** @var User&MockObject */
    private $user;

    private Authenticator $authenticator;

    protected function setUp(): void
    {
        $this->config         = $this->createMock(Config::class);
        $this->accessTokens   = $this->createMock(AccessTokenStorage::class);
        $this->tokenReader    = $this->createMock(UserTokenReaderInterface::class);
        $this->tokenValidator = $this->createMock(UserTokenValidatorInterface::class);

        $this->accessTokens->method('isOwnToken')
            ->willReturnCallback(static fn(string $token) => str_starts_with($token, AccessTokenStorage::PREFIX));

        $role = $this->createMock(Role::class);
        $role->method('getId')->willReturn('3');

        $this->user = $this->createMock(User::class);
        $this->user->method('load')->willReturnSelf();
        $this->user->method('getRole')->willReturn($role);

        $userFactory = $this->createMock(UserFactory::class);
        $userFactory->method('create')->willReturn($this->user);

        $this->authenticator = new Authenticator(
            $this->config,
            $this->accessTokens,
            $this->tokenReader,
            $this->tokenValidator,
            $userFactory,
            $this->createMock(AclRetriever::class)
        );
    }

    private function activeAdmin(bool $active = true): void
    {
        $this->user->method('getId')->willReturn('7');
        $this->user->method('getIsActive')->willReturn($active ? '1' : '0');
    }

    /**
     * @return Http&MockObject
     */
    private function request(?string $authorization)
    {
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_REDIRECT_HTTP_AUTHORIZATION']);

        $request = $this->createMock(Http::class);
        $request->method('getHeader')->willReturnCallback(
            static fn($name) => $name === 'Authorization' && $authorization !== null ? $authorization : false
        );

        return $request;
    }

    public function testMcpTokenAuthenticatesAndCarriesTheClient(): void
    {
        $row = ['entity_id' => '5', 'admin_id' => '7', 'client_id' => 'mcp-abc', 'last_used_at' => null];
        $this->config->method('isOauthEnabled')->willReturn(true);
        $this->accessTokens->expects($this->once())->method('findActive')->with('mcpat_good')->willReturn($row);
        $this->accessTokens->expects($this->once())->method('touch')->with($row);
        $this->tokenReader->expects($this->never())->method('read');
        $this->activeAdmin();

        $result = $this->authenticator->authenticate($this->request('Bearer mcpat_good'));

        $this->assertTrue($result['success']);
        $this->assertSame(7, $this->authenticator->getAdminUserId());
        $this->assertSame(3, $this->authenticator->getAdminRoleId());
        $this->assertSame('mcp-abc', $this->authenticator->getClientId());
        $this->assertSame(Authenticator::METHOD_OAUTH, $this->authenticator->getAuthMethod());
    }

    public function testRevokedOrExpiredMcpTokenIsRejected(): void
    {
        $this->config->method('isOauthEnabled')->willReturn(true);
        $this->accessTokens->method('findActive')->willReturn(null); // revoked, expired or unknown

        $result = $this->authenticator->authenticate($this->request('Bearer mcpat_revoked'));

        $this->assertFalse($result['success']);
        $this->assertNull($this->authenticator->getAdminUserId());
    }

    public function testMcpTokenStopsWorkingWhenOauthIsSwitchedOff(): void
    {
        $this->config->method('isOauthEnabled')->willReturn(false);
        $this->accessTokens->expects($this->never())->method('findActive');

        $this->assertFalse($this->authenticator->authenticate($this->request('Bearer mcpat_good'))['success']);
    }

    public function testMcpTokenOfADeactivatedAdminIsRejected(): void
    {
        $this->config->method('isOauthEnabled')->willReturn(true);
        $this->accessTokens->method('findActive')->willReturn(['entity_id' => '5', 'admin_id' => '7', 'client_id' => 'mcp-abc']);
        $this->accessTokens->expects($this->never())->method('touch');
        $this->activeAdmin(false);

        $this->assertFalse($this->authenticator->authenticate($this->request('Bearer mcpat_good'))['success']);
        $this->assertNull($this->authenticator->getAdminUserId());
    }

    public function testNativeAdminTokenIsRefusedByDefault(): void
    {
        $this->config->method('isAdminTokenAllowed')->willReturn(false);
        $this->tokenReader->expects($this->never())->method('read');
        $this->tokenValidator->expects($this->never())->method('validate');

        $result = $this->authenticator->authenticate($this->request('Bearer eyJhbGciOi.native.jwt'));

        $this->assertFalse($result['success']);
    }

    public function testNativeAdminTokenWorksOnlyWhenOptedIn(): void
    {
        $context = $this->createMock(UserContextInterface::class);
        $context->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_ADMIN);
        $context->method('getUserId')->willReturn(7);
        $userToken = $this->createMock(UserToken::class);
        $userToken->method('getUserContext')->willReturn($context);

        $this->config->method('isAdminTokenAllowed')->willReturn(true);
        $this->tokenReader->expects($this->once())->method('read')->with('eyJ.native.jwt')->willReturn($userToken);
        $this->tokenValidator->expects($this->once())->method('validate')->with($userToken);
        $this->accessTokens->expects($this->never())->method('findActive');
        $this->activeAdmin();

        $result = $this->authenticator->authenticate($this->request('Bearer eyJ.native.jwt'));

        $this->assertTrue($result['success']);
        $this->assertSame(Authenticator::METHOD_ADMIN_TOKEN, $this->authenticator->getAuthMethod());
        $this->assertNull($this->authenticator->getClientId());
    }

    public function testCustomerTokenIsNotAnAdminToken(): void
    {
        $context = $this->createMock(UserContextInterface::class);
        $context->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $userToken = $this->createMock(UserToken::class);
        $userToken->method('getUserContext')->willReturn($context);

        $this->config->method('isAdminTokenAllowed')->willReturn(true);
        $this->tokenReader->method('read')->willReturn($userToken);

        $this->assertFalse($this->authenticator->authenticate($this->request('Bearer eyJ.customer.jwt'))['success']);
    }

    public function testTokenInTheQueryStringIsIgnored(): void
    {
        $this->config->method('isOauthEnabled')->willReturn(true);
        $this->config->method('isAdminTokenAllowed')->willReturn(true);
        $this->accessTokens->expects($this->never())->method('findActive');
        $this->tokenReader->expects($this->never())->method('read');

        $request = $this->request(null);
        $request->method('getParam')->willReturn('mcpat_good'); // ?token=mcpat_good
        $request->expects($this->never())->method('getParam');

        $result = $this->authenticator->authenticate($request);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Authorization', $result['error']);
    }

    public function testNonBearerSchemeIsRejected(): void
    {
        $this->accessTokens->expects($this->never())->method('findActive');

        $this->assertFalse($this->authenticator->authenticate($this->request('Basic dXNlcjpwYXNz'))['success']);
    }

    public function testIdentityIsClearedBetweenRequests(): void
    {
        $this->config->method('isOauthEnabled')->willReturn(true);
        $this->accessTokens->method('findActive')->willReturnOnConsecutiveCalls(
            ['entity_id' => '5', 'admin_id' => '7', 'client_id' => 'mcp-abc'],
            null
        );
        $this->activeAdmin();

        $this->assertTrue($this->authenticator->authenticate($this->request('Bearer mcpat_good'))['success']);
        $this->assertFalse($this->authenticator->authenticate($this->request('Bearer mcpat_bad'))['success']);
        $this->assertNull($this->authenticator->getAdminUserId());
        $this->assertNull($this->authenticator->getClientId());
        $this->assertFalse($this->authenticator->canUseTool('scandiweb_mcp_whoami'));
    }
}
