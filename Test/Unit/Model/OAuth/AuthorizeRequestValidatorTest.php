<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\OAuth;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\OAuth\AuthorizeRequestValidator;
use Scandiweb\Mcp\Model\OAuth\ClientBook;
use Scandiweb\Mcp\Model\OAuth\OAuthRejection;
use Scandiweb\Mcp\Model\OAuth\Pkce;
use Scandiweb\Mcp\Model\OAuth\RedirectMatcher;
use Scandiweb\Mcp\Model\OAuth\Urls;

class AuthorizeRequestValidatorTest extends TestCase
{
    private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';
    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    private function validator(?array $client): AuthorizeRequestValidator
    {
        $clients = $this->createMock(ClientBook::class);
        $clients->method('get')->willReturn($client);
        $clients->method('normaliseId')->willReturnArgument(0);
        $urls = $this->createMock(Urls::class);
        $urls->method('getResource')->willReturn('https://shop.test/rest/V1/mcp');
        return new AuthorizeRequestValidator($clients, new RedirectMatcher(), new Pkce(), $urls);
    }

    private function client(string $scopes = 'mcp:read'): array
    {
        return ['client_id' => 'c1', 'name' => 'Claude', 'redirect_uris' => [self::REDIRECT],
            'allowed_scopes' => explode(' ', $scopes), 'revoked' => 0];
    }

    private function params(array $override = []): array
    {
        return $override + ['response_type' => 'code', 'client_id' => 'c1', 'redirect_uri' => self::REDIRECT,
            'code_challenge' => self::CHALLENGE, 'code_challenge_method' => 'S256', 'state' => 'xyz'];
    }

    public function testValidRequestIsNormalised(): void
    {
        $result = $this->validator($this->client())->validate($this->params());
        $this->assertSame('c1', $result['client_id']);
        $this->assertSame('mcp:read', $result['scope']);
        $this->assertSame('xyz', $result['state']);
    }

    public function testUnknownClientNeverRedirects(): void
    {
        try {
            $this->validator(null)->validate($this->params());
            $this->fail('expected exception');
        } catch (OAuthRejection $e) {
            $this->assertFalse($e->isRedirectable());
        }
    }

    public function testRevokedClientNeverRedirects(): void
    {
        $this->expectException(OAuthRejection::class);
        $this->validator(['revoked' => 1] + $this->client())->validate($this->params());
    }

    public function testRedirectMismatchNeverRedirects(): void
    {
        try {
            $this->validator($this->client())->validate($this->params(['redirect_uri' => 'https://evil.test/cb']));
            $this->fail('expected exception');
        } catch (OAuthRejection $e) {
            $this->assertFalse($e->isRedirectable());
        }
    }

    public function testMissingPkceIsRejectedWithRedirect(): void
    {
        try {
            $this->validator($this->client())->validate($this->params(['code_challenge' => '']));
            $this->fail('expected exception');
        } catch (OAuthRejection $e) {
            $this->assertTrue($e->isRedirectable());
            $this->assertSame('invalid_request', $e->getError());
        }
    }

    public function testPlainPkceIsRejected(): void
    {
        $this->expectException(OAuthRejection::class);
        $this->validator($this->client())->validate($this->params(['code_challenge_method' => 'plain']));
    }

    public function testScopeIsLimitedToClient(): void
    {
        $result = $this->validator($this->client())->validate($this->params(['scope' => 'mcp:read mcp:write']));
        $this->assertSame('mcp:read', $result['scope']);

        $result = $this->validator($this->client('mcp:read mcp:write'))->validate($this->params(['scope' => 'mcp:write']));
        $this->assertSame('mcp:write', $result['scope']);
    }

    public function testForeignResourceIsRejected(): void
    {
        $this->expectException(OAuthRejection::class);
        $this->validator($this->client())->validate($this->params(['resource' => 'https://other.test/mcp']));
    }

    public function testOwnResourceIsAccepted(): void
    {
        $result = $this->validator($this->client())->validate($this->params(['resource' => 'https://shop.test/rest/V1/mcp']));
        $this->assertSame('c1', $result['client_id']);
    }
}
