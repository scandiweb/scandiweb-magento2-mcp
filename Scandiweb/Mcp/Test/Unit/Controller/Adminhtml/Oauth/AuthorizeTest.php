<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Controller\Adminhtml\Oauth;

use Magento\Framework\Data\Form\FormKey;
use Scandiweb\Mcp\Controller\Adminhtml\Oauth\Authorize;
use Scandiweb\Mcp\Service\EndpointGuard;

/**
 * The consent screen: it must show where access goes, must not trust the client
 * name, and must not render a form for a request that would not be honoured.
 */
class AuthorizeTest extends ConsentTestCase
{
    /**
     * @param array<string,mixed> $params
     */
    private function controller(array $params, string $method = 'GET'): Authorize
    {
        $formKey = $this->createMock(FormKey::class);
        $formKey->method('getFormKey')->willReturn('f0rmk3y');

        return new Authorize(
            $this->context($params, $method),
            $this->rawFactory(),
            $formKey,
            $this->config,
            $this->guard,
            $this->requestValidator(),
            $this->redirectUriValidator(),
            $this->pendingAuthorization()
        );
    }

    /**
     * @param array<string,mixed> $params
     */
    private function render(array $params): string
    {
        $this->controller($params)->execute();

        return $this->rawContents;
    }

    /**
     * What Magento does for a visitor who is not logged in: the login plugin
     * forwards to the login form and the action is dispatched without executing.
     *
     * @param array<string,mixed> $params
     */
    private function arriveLoggedOut(array $params, string $method = 'GET'): void
    {
        $this->loggedIn = false;
        $controller     = $this->controller($params, $method);
        $controller->dispatch($controller->getRequest());
    }

    public function testRequestIsKeptWhenTheAdminHasToLogInFirst(): void
    {
        $this->arriveLoggedOut($this->params(['key' => 'abc', 'unrelated' => 'x']));

        $kept = $this->pendingAuthorization()->resume();
        $this->assertSame($this->params(), $kept, 'only the OAuth parameters are kept');
        $this->assertSame('', $this->rawContents, 'nothing is rendered before login');
    }

    /**
     * @dataProvider invalidProvider
     * @param array<string,mixed> $override
     */
    public function testInvalidRequestIsNotKeptForAfterLogin(array $override): void
    {
        $this->arriveLoggedOut($this->params($override));

        $this->assertFalse($this->pendingAuthorization()->exists());
    }

    public function testNothingIsKeptForAPostOrWhileOauthIsOff(): void
    {
        $this->arriveLoggedOut($this->params(), 'POST');
        $this->assertFalse($this->pendingAuthorization()->exists());

        $this->guard->method('check')->willReturn(EndpointGuard::STATUS_DISABLED);
        $this->arriveLoggedOut($this->params());
        $this->assertFalse($this->pendingAuthorization()->exists());
    }

    public function testShowingTheConsentScreenClearsTheKeptRequest(): void
    {
        $this->pendingAuthorization()->remember($this->params());

        $this->render($this->params());

        $this->assertFalse($this->pendingAuthorization()->exists());
    }

    public function testShowsTheDestinationHostAndTheActingAdmin(): void
    {
        $html = $this->render($this->params());

        $this->assertSame(200, $this->rawCode);
        $this->assertStringContainsString('<dd class="dest"><b>claude.ai</b></dd>', $html);
        $this->assertStringContainsString('content.editor', $html);
        $this->assertStringContainsString('not verified', $html);
        $this->assertStringContainsString('name="form_key" value="f0rmk3y"', $html);
        $this->assertStringContainsString('name="code_challenge" value="' . self::CHALLENGE . '"', $html);
        $this->assertStringContainsString('4 hours', $html);
    }

    public function testClientNameCannotInjectMarkupOrImpersonateTheDestination(): void
    {
        $this->clientRow['client_name'] = '<script>alert(1)</script>"><b>claude.ai</b>';

        $html = $this->render($this->params());

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        // The destination row is still the real host, exactly once.
        $this->assertSame(1, substr_count($html, '<dd class="dest">'));
        $this->assertStringContainsString('<dd class="dest"><b>claude.ai</b></dd>', $html);
    }

    public function testRequestParametersAreEscapedInHiddenFields(): void
    {
        $html = $this->render($this->params(['state' => '"><img src=x onerror=alert(1)>']));

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('&quot;&gt;&lt;img', $html);
    }

    public function testLoopbackDestinationIsDescribedAsThisComputer(): void
    {
        $this->clientRow['redirect_uris'] = ['http://localhost:33418/callback'];

        $html = $this->render($this->params(['redirect_uri' => 'http://localhost:33418/callback']));

        $this->assertStringContainsString('<b>localhost</b>', $html);
        $this->assertStringContainsString('running on this computer', $html);
    }

    /**
     * @dataProvider invalidProvider
     * @param array<string,mixed> $override
     */
    public function testNoConsentFormForAnInvalidRequest(array $override): void
    {
        $html = $this->render($this->params($override));

        $this->assertSame(400, $this->rawCode);
        $this->assertStringNotContainsString('<form', $html);
    }

    public static function invalidProvider(): array
    {
        return [
            'unknown client'        => [['client_id' => 'mcp-nope']],
            'unregistered redirect' => [['redirect_uri' => 'https://attacker.example/cb']],
            'no PKCE'               => [['code_challenge' => '']],
            'PKCE plain'            => [['code_challenge_method' => 'plain']],
            'implicit flow'         => [['response_type' => 'token']],
        ];
    }

    public function testDisabledOauthAnswers404(): void
    {
        $this->guard->method('check')->willReturn(EndpointGuard::STATUS_DISABLED);

        $html = $this->render($this->params());

        $this->assertSame(404, $this->rawCode);
        $this->assertStringNotContainsString('<form', $html);
    }
}
