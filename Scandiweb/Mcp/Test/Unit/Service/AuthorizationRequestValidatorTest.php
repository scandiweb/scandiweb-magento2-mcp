<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Service\AuthorizationRequestValidator;
use Scandiweb\Mcp\Service\OAuthStorage;
use Scandiweb\Mcp\Service\Pkce;
use Scandiweb\Mcp\Service\RedirectUriValidator;

class AuthorizationRequestValidatorTest extends TestCase
{
    private const REDIRECT  = 'https://claude.ai/api/mcp/auth_callback';
    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    /**
     * @param string[] $allowedHosts
     * @param string[] $registered
     */
    private function validator(array $allowedHosts = ['claude.ai'], array $registered = [self::REDIRECT]): AuthorizationRequestValidator
    {
        $storage = $this->createMock(OAuthStorage::class);
        $storage->method('getClient')->willReturnCallback(
            static fn(string $id) => $id === 'mcp-known'
                ? ['client_id' => 'mcp-known', 'client_name' => 'Claude', 'redirect_uris' => $registered]
                : null
        );

        $config = $this->createMock(Config::class);
        $config->method('getAllowedRedirectHosts')->willReturn($allowedHosts);
        $config->method('isLoopbackRedirectAllowed')->willReturn(true);

        return new AuthorizationRequestValidator($storage, new RedirectUriValidator($config), new Pkce());
    }

    /**
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    private function request(array $override = []): array
    {
        return array_merge([
            'client_id'             => 'mcp-known',
            'redirect_uri'          => self::REDIRECT,
            'response_type'         => 'code',
            'state'                 => 'xyz',
            'code_challenge'        => self::CHALLENGE,
            'code_challenge_method' => 'S256',
        ], $override);
    }

    public function testValidRequestPasses(): void
    {
        $result = $this->validator()->validate($this->request(['unrelated' => 'dropped']));

        $this->assertNull($result['error']);
        $this->assertSame('Claude', $result['client']['client_name']);
        $this->assertSame(self::REDIRECT, $result['params']['redirect_uri']);
        $this->assertArrayNotHasKey('unrelated', $result['params']);
    }

    /**
     * @dataProvider invalidProvider
     * @param array<string,mixed> $override
     */
    public function testInvalidRequestIsRejected(array $override): void
    {
        $this->assertNotNull($this->validator()->validate($this->request($override))['error']);
    }

    public static function invalidProvider(): array
    {
        return [
            'unknown client'             => [['client_id' => 'mcp-unknown']],
            'missing client'             => [['client_id' => '']],
            'unregistered redirect'      => [['redirect_uri' => 'https://claude.ai/other']],
            'redirect to another host'   => [['redirect_uri' => 'https://attacker.example/cb']],
            'missing redirect'           => [['redirect_uri' => '']],
            'array redirect'             => [['redirect_uri' => [self::REDIRECT]]],
            'implicit flow'              => [['response_type' => 'token']],
            'PKCE missing'               => [['code_challenge' => '']],
            'PKCE method missing'        => [['code_challenge_method' => '']],
            'PKCE plain'                 => [['code_challenge_method' => 'plain']],
            'PKCE malformed challenge'   => [['code_challenge' => 'abc']],
            'oversized state'            => [['state' => str_repeat('s', 2000)]],
            'oversized scope'            => [['scope' => str_repeat('s', 2000)]],
        ];
    }

    public function testRegisteredRedirectIsRefusedOnceItsHostLeavesTheAllowlist(): void
    {
        // The client registered while claude.ai was allowed; the admin has since removed it.
        $result = $this->validator(['chatgpt.com'])->validate($this->request());

        $this->assertNotNull($result['error']);
        $this->assertNull($result['client'], 'no client is returned, so nothing can be redirected to it');
    }

    public function testRedirectRegisteredBeforeValidationExistedIsStillChecked(): void
    {
        // A row written by an older version may hold a URI the validator would never accept.
        $legacy = 'https://attacker.example/cb';
        $result = $this->validator(['claude.ai'], [$legacy])->validate($this->request(['redirect_uri' => $legacy]));

        $this->assertNotNull($result['error']);
    }
}
