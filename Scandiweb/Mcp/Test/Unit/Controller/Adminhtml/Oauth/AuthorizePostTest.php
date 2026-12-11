<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Controller\Adminhtml\Oauth;

use Scandiweb\Mcp\Controller\Adminhtml\Oauth\AuthorizePost;
use Scandiweb\Mcp\Service\EndpointGuard;
use Scandiweb\Mcp\Service\RequestLogger;

/**
 * The admin's decision: a code is issued only for a request that validates, and
 * the browser is only ever sent to a redirect URI that validated. "Redirected"
 * here means the returned page navigates there (see the controller for why it is
 * not a 302).
 */
class AuthorizePostTest extends ConsentTestCase
{
    /**
     * @param array<string,mixed> $params
     */
    private function post(array $params): void
    {
        (new AuthorizePost(
            $this->context($params),
            $this->rawFactory(),
            $this->storage,
            $this->guard,
            $this->requestValidator(),
            $this->createMock(RequestLogger::class)
        ))->execute();
    }

    public function testApprovalIssuesACodeBoundToAdminClientRedirectAndChallenge(): void
    {
        $this->storage->expects($this->once())->method('createAuthCode')->with([
            'client_id'             => 'mcp-known',
            'admin_id'              => 7,
            'redirect_uri'          => self::REDIRECT,
            'scope'                 => null,
            'code_challenge'        => self::CHALLENGE,
            'code_challenge_method' => 'S256',
            'resource'              => null,
        ])->willReturn('c0de');
        $this->storage->expects($this->once())->method('markClientAuthorized')->with('mcp-known');

        $this->post($this->params(['approve' => '1']));

        $this->assertSame(self::REDIRECT . '?code=c0de&state=st4te', $this->redirectedTo);
    }

    public function testBrowserIsSentOnByAPageNotAnHttpRedirect(): void
    {
        $this->storage->method('createAuthCode')->willReturn('c0de');

        $this->post($this->params(['approve' => '1']));

        $this->assertSame(200, $this->rawCode);
        $this->assertStringContainsString('<a href="' . self::REDIRECT . '?code=c0de&amp;state=st4te">', $this->rawContents);
        $this->assertStringContainsString('no-referrer', $this->rawContents);
    }

    public function testRedirectUriCannotInjectMarkupIntoThatPage(): void
    {
        $redirect = 'https://claude.ai/cb?x="><script>alert(1)</script>';
        $this->clientRow['redirect_uris'] = [$redirect];
        $this->storage->method('createAuthCode')->willReturn('c0de');

        $this->post($this->params(['approve' => '1', 'redirect_uri' => $redirect]));

        $this->assertStringNotContainsString('<script>', $this->rawContents);
        $this->assertSame($redirect . '&code=c0de&state=st4te', $this->redirectedTo);
    }

    public function testCodeIsBoundToTheStoredClientIdNotTheSubmittedSpelling(): void
    {
        $this->storage->expects($this->once())->method('createAuthCode')
            ->with($this->callback(static fn(array $data) => $data['client_id'] === 'mcp-known'))->willReturn('c0de');
        $this->storage->expects($this->once())->method('markClientAuthorized')->with('mcp-known');

        $this->post($this->params(['approve' => '1', 'client_id' => 'MCP-Known']));
    }

    public function testDenialRedirectsWithAnErrorAndIssuesNothing(): void
    {
        $this->storage->expects($this->never())->method('createAuthCode');
        $this->storage->expects($this->never())->method('markClientAuthorized');

        $this->post($this->params(['deny' => '1']));

        $this->assertSame(self::REDIRECT . '?error=access_denied&state=st4te', $this->redirectedTo);
    }

    public function testPostWithoutADecisionIsTreatedAsDenial(): void
    {
        $this->storage->expects($this->never())->method('createAuthCode');

        $this->post($this->params());

        $this->assertStringContainsString('error=access_denied', (string)$this->redirectedTo);
    }

    /**
     * A tampered form must neither get a code nor bounce the admin to the tampered URI.
     *
     * @dataProvider tamperedProvider
     * @param array<string,mixed> $override
     */
    public function testTamperedRequestGetsNoCodeAndNoRedirect(array $override): void
    {
        $this->storage->expects($this->never())->method('createAuthCode');
        $this->storage->expects($this->never())->method('markClientAuthorized');

        $this->post($this->params(['approve' => '1'] + $override));

        $this->assertSame(400, $this->rawCode);
        $this->assertNull($this->redirectedTo);
    }

    public static function tamperedProvider(): array
    {
        return [
            'redirect swapped to attacker' => [['redirect_uri' => 'https://attacker.example/cb']],
            'unknown client'               => [['client_id' => 'mcp-nope']],
            'challenge stripped'           => [['code_challenge' => '']],
            'challenge method downgraded'  => [['code_challenge_method' => 'plain']],
            'response_type changed'        => [['response_type' => 'token']],
        ];
    }

    public function testRedirectWithExistingQueryStringIsExtendedNotReplaced(): void
    {
        $redirect = 'https://claude.ai/cb?tenant=1';
        $this->clientRow['redirect_uris'] = [$redirect];
        $this->storage->method('createAuthCode')->willReturn('c0de');

        $this->post($this->params(['approve' => '1', 'redirect_uri' => $redirect]));

        $this->assertSame($redirect . '&code=c0de&state=st4te', $this->redirectedTo);
    }

    public function testDisabledOauthIssuesNothing(): void
    {
        $this->guard->method('check')->willReturn(EndpointGuard::STATUS_DISABLED);
        $this->storage->expects($this->never())->method('createAuthCode');

        $this->post($this->params(['approve' => '1']));

        $this->assertSame(404, $this->rawCode);
        $this->assertNull($this->redirectedTo);
    }
}
