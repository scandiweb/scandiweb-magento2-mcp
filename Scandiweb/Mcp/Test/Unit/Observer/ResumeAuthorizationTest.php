<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Observer;

use Magento\Backend\App\AbstractAction;
use Magento\Backend\Model\Auth\Session as AuthSession;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\ActionFlag;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Observer\ResumeAuthorization;
use Scandiweb\Mcp\Service\PendingAuthorization;
use Scandiweb\Mcp\Test\Unit\FakeBackendSession;

/**
 * After a login that interrupted an authorization, the admin is sent back to the
 * consent screen — once things settle, and without fighting other redirects.
 */
class ResumeAuthorizationTest extends TestCase
{
    private const PARAMS = ['client_id' => 'mcp-abc', 'redirect_uri' => 'https://claude.ai/cb', 'state' => 's'];

    private PendingAuthorization $pending;

    private bool $loggedIn = true;

    /** @var array<string,bool> */
    private array $flags = [];

    private ?string $redirectedTo = null;

    private ResumeAuthorization $observer;

    protected function setUp(): void
    {
        $this->pending = new PendingAuthorization(new FakeBackendSession());

        $authSession = $this->createMock(AuthSession::class);
        $authSession->method('isLoggedIn')->willReturnCallback(fn() => $this->loggedIn);

        $url = $this->createMock(UrlInterface::class);
        $url->method('getUrl')->willReturnCallback(
            static fn($route, $params) => 'https://store.example/admin/' . $route . '/key/k3y/?' . http_build_query($params['_query'])
        );

        $actionFlag = $this->createMock(ActionFlag::class);
        $actionFlag->method('get')->willReturnCallback(fn($action, $flag) => $this->flags[$flag] ?? false);
        $actionFlag->method('set')->willReturnCallback(function ($action, $flag, $value) use ($actionFlag) {
            $this->flags[$flag] = (bool)$value;

            return $actionFlag;
        });

        $this->observer = new ResumeAuthorization($this->pending, $authSession, $url, $actionFlag);
    }

    private function visit(string $fullActionName, bool $get = true, bool $ajax = false): void
    {
        $request = $this->createMock(Http::class);
        $request->method('getFullActionName')->willReturn($fullActionName);
        $request->method('isGet')->willReturn($get);
        $request->method('isAjax')->willReturn($ajax);

        $response = $this->createMock(HttpResponse::class);
        $response->method('setRedirect')->willReturnCallback(function ($url) use ($response) {
            $this->redirectedTo = (string)$url;

            return $response;
        });
        $action = $this->createMock(AbstractAction::class);
        $action->method('getResponse')->willReturn($response);

        $this->redirectedTo = null;
        $observer           = new Observer();
        $observer->setData('event', new Event(['request' => $request, 'controller_action' => $action]));
        $this->observer->execute($observer);
    }

    public function testDoesNothingWhenNoRequestIsWaiting(): void
    {
        $this->visit('adminhtml_dashboard_index');

        $this->assertNull($this->redirectedTo);
        $this->assertSame([], $this->flags);
    }

    public function testFirstPageAfterLoginGoesBackToTheConsentScreen(): void
    {
        $this->pending->remember(self::PARAMS);

        $this->visit('adminhtml_dashboard_index');

        $this->assertSame(
            'https://store.example/admin/scandiweb_mcp/oauth/authorize/key/k3y/?' . http_build_query(self::PARAMS),
            $this->redirectedTo
        );
        $this->assertTrue($this->flags[ActionInterface::FLAG_NO_DISPATCH], 'the dashboard itself is not rendered');
        $this->assertTrue($this->pending->exists(), 'kept until the consent screen is actually shown');
    }

    public function testWaitsUntilTheAdminIsLoggedIn(): void
    {
        $this->pending->remember(self::PARAMS);
        $this->loggedIn = false;

        $this->visit('adminhtml_auth_login');
        $this->visit('adminhtml_dashboard_index');

        $this->assertNull($this->redirectedTo);
        $this->assertTrue($this->pending->exists());
    }

    /**
     * @dataProvider leftAloneProvider
     */
    public function testLeavesOtherRequestsAlone(string $fullActionName, bool $get, bool $ajax): void
    {
        $this->pending->remember(self::PARAMS);

        $this->visit($fullActionName, $get, $ajax);

        $this->assertNull($this->redirectedTo);
        $this->assertSame([], $this->flags);
        $this->assertTrue($this->pending->exists());
    }

    public static function leftAloneProvider(): array
    {
        return [
            'two-factor page'        => ['tfa_tfa_index', true, false],
            'two-factor provider'    => ['tfa_google_auth', true, false],
            'the consent screen'     => ['scandiweb_mcp_oauth_authorize', true, false],
            'logout'                 => ['adminhtml_auth_logout', true, false],
            'forced password change' => ['adminhtml_system_account_index', true, false],
            'a form post'            => ['adminhtml_dashboard_index', false, false],
            'an ajax call'           => ['mui_index_render', true, true],
        ];
    }

    /**
     * Two-factor authentication redirects on the same event; whichever runs first,
     * the admin must end up on the 2FA page now and the consent screen afterwards.
     */
    public function testDoesNotOverrideAnotherRedirectAndResumesAfterIt(): void
    {
        $this->pending->remember(self::PARAMS);

        $this->flags[ActionInterface::FLAG_NO_DISPATCH] = true; // 2FA got there first
        $this->visit('adminhtml_dashboard_index');
        $this->assertNull($this->redirectedTo);

        $this->flags = [];                                      // next request, 2FA passed
        $this->visit('adminhtml_dashboard_index');
        $this->assertNotNull($this->redirectedTo);
    }

    public function testNeverLoopsWhenSomethingKeepsRedirectingAway(): void
    {
        $this->pending->remember(self::PARAMS);

        $redirects = 0;
        for ($i = 0; $i < 10; $i++) {
            $this->flags = [];
            $this->visit('sales_order_index');
            $redirects += $this->redirectedTo !== null ? 1 : 0;
        }

        $this->assertSame(3, $redirects);
        $this->assertFalse($this->pending->exists());
    }
}
