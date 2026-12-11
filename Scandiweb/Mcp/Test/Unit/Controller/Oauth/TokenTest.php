<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Controller\Oauth;

use Magento\Framework\App\RequestInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Controller\Oauth\Token;
use Scandiweb\Mcp\Service\AccessTokenStorage;
use Scandiweb\Mcp\Service\EndpointGuard;
use Scandiweb\Mcp\Service\OAuthStorage;
use Scandiweb\Mcp\Service\Pkce;
use Scandiweb\Mcp\Service\RequestLogger;

/**
 * Token endpoint: PKCE is mandatory, codes are checked against client and
 * redirect, and the issued token is an MCP token (never a Magento admin token).
 */
class TokenTest extends TestCase
{
    use JsonResultTrait;

    private const VERIFIER  = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
    private const REDIRECT  = 'https://claude.ai/api/mcp/auth_callback';

    /** @var OAuthStorage&MockObject */
    private $storage;

    /** @var AccessTokenStorage&MockObject */
    private $accessTokens;

    /** @var EndpointGuard&MockObject */
    private $guard;

    protected function setUp(): void
    {
        $this->storage      = $this->createMock(OAuthStorage::class);
        $this->accessTokens = $this->createMock(AccessTokenStorage::class);
        $this->guard        = $this->createMock(EndpointGuard::class);
    }

    /**
     * @param array<string,mixed> $params
     */
    private function execute(array $params): void
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(static fn($name) => $params[$name] ?? null);

        (new Token(
            $request,
            $this->jsonFactory(),
            $this->storage,
            $this->accessTokens,
            $this->guard,
            new Pkce(),
            $this->createMock(RequestLogger::class)
        ))->execute();
    }

    /**
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    private function params(array $override = []): array
    {
        return array_merge([
            'grant_type'    => 'authorization_code',
            'code'          => 'the-code',
            'client_id'     => 'mcp-abc',
            'redirect_uri'  => self::REDIRECT,
            'code_verifier' => self::VERIFIER,
        ], $override);
    }

    /**
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    private function codeRow(array $override = []): array
    {
        return array_merge([
            'entity_id'             => '1',
            'client_id'             => 'mcp-abc',
            'admin_id'              => '7',
            'redirect_uri'          => self::REDIRECT,
            'scope'                 => null,
            'code_challenge'        => self::CHALLENGE,
            'code_challenge_method' => 'S256',
            'expires_at'            => (string)(time() + 60),
        ], $override);
    }

    public function testIssuesMcpTokenForAValidExchange(): void
    {
        $this->storage->expects($this->once())->method('consumeAuthCode')->with('the-code')->willReturn($this->codeRow());
        $this->storage->method('getClient')->willReturn(['client_id' => 'mcp-abc', 'redirect_uris' => [self::REDIRECT]]);
        $this->accessTokens->expects($this->once())->method('issue')->with(7, 'mcp-abc', null)
            ->willReturn(['token' => 'mcpat_example', 'expires_in' => 14400]);

        $this->execute($this->params());

        $this->assertSame(200, $this->responseCode);
        $this->assertSame('mcpat_example', $this->responseData['access_token']);
        $this->assertSame('Bearer', $this->responseData['token_type']);
        $this->assertSame(14400, $this->responseData['expires_in']);
        $this->assertSame('no-store', $this->responseHeaders['Cache-Control']);
    }

    public function testDisabledEndpointAnswers404WithoutTouchingTheCode(): void
    {
        $this->guard->method('check')->willReturn(EndpointGuard::STATUS_DISABLED);
        $this->storage->expects($this->never())->method('consumeAuthCode');
        $this->accessTokens->expects($this->never())->method('issue');

        $this->execute($this->params());

        $this->assertSame(404, $this->responseCode);
    }

    public function testBlockedIpAnswers403(): void
    {
        $this->guard->method('check')->willReturn(EndpointGuard::STATUS_IP_BLOCKED);
        $this->accessTokens->expects($this->never())->method('issue');

        $this->execute($this->params());

        $this->assertSame(403, $this->responseCode);
    }

    public function testOnlyAuthorizationCodeGrantIsSupported(): void
    {
        $this->storage->expects($this->never())->method('consumeAuthCode');

        $this->execute($this->params(['grant_type' => 'client_credentials']));

        $this->assertSame(400, $this->responseCode);
        $this->assertSame('unsupported_grant_type', $this->responseData['error']);
    }

    public function testUnknownExpiredOrReusedCodeIsRejected(): void
    {
        // consumeAuthCode() returns null for all three cases.
        $this->storage->method('consumeAuthCode')->willReturn(null);
        $this->accessTokens->expects($this->never())->method('issue');

        $this->execute($this->params());

        $this->assertSame(400, $this->responseCode);
        $this->assertSame('invalid_grant', $this->responseData['error']);
    }

    /**
     * @dataProvider rejectedExchangeProvider
     * @param array<string,mixed> $rowOverride
     * @param array<string,mixed> $paramOverride
     */
    public function testNoTokenIsIssued(array $rowOverride, array $paramOverride): void
    {
        $this->storage->method('consumeAuthCode')->willReturn($this->codeRow($rowOverride));
        $this->storage->method('getClient')->willReturn(['client_id' => 'mcp-abc', 'redirect_uris' => [self::REDIRECT]]);
        $this->accessTokens->expects($this->never())->method('issue');

        $this->execute($this->params($paramOverride));

        $this->assertSame(400, $this->responseCode);
        $this->assertSame('invalid_grant', $this->responseData['error']);
        $this->assertArrayNotHasKey('access_token', $this->responseData);
    }

    public static function rejectedExchangeProvider(): array
    {
        return [
            'code row without a challenge (PKCE is not optional)' => [['code_challenge' => null, 'code_challenge_method' => null], []],
            'code row with an empty challenge'                    => [['code_challenge' => ''], []],
            'no challenge and no verifier'                        => [['code_challenge' => ''], ['code_verifier' => '']],
            'missing verifier'                                    => [[], ['code_verifier' => '']],
            'wrong verifier'                                      => [[], ['code_verifier' => str_repeat('b', 43)]],
            'plain method stored'                                 => [['code_challenge' => self::VERIFIER, 'code_challenge_method' => 'plain'], []],
            'client_id mismatch'                                  => [[], ['client_id' => 'mcp-other']],
            'redirect_uri mismatch'                               => [[], ['redirect_uri' => 'https://claude.ai/other']],
            'array verifier'                                      => [[], ['code_verifier' => [self::VERIFIER]]],
        ];
    }

    public function testDeletedClientCannotRedeemACode(): void
    {
        $this->storage->method('consumeAuthCode')->willReturn($this->codeRow());
        $this->storage->method('getClient')->willReturn(null);
        $this->accessTokens->expects($this->never())->method('issue');

        $this->execute($this->params());

        $this->assertSame(400, $this->responseCode);
        $this->assertSame('invalid_client', $this->responseData['error']);
    }
}
