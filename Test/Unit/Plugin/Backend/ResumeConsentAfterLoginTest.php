<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Plugin\Backend;

use Magento\Backend\Model\Auth\Session as AuthSession;
use Magento\Backend\Model\Url;
use Magento\Framework\App\ActionFlag;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Request\Http as Request;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Stdlib\Cookie\CookieMetadata;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\Cookie\PublicCookieMetadata;
use Magento\Framework\Stdlib\CookieManagerInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\OAuth\PendingAuthorization;
use Scandiweb\Mcp\Model\OAuth\PendingConsentCookie;
use Scandiweb\Mcp\Observer\RememberPendingConsent;
use Scandiweb\Mcp\Plugin\Backend\ResumeConsentAfterLogin;

class ResumeConsentAfterLoginTest extends TestCase
{
    private array $cache = [];
    private array $cookies = [];
    private PendingAuthorization $pending;
    private PendingConsentCookie $cookie;

    protected function setUp(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('save')->willReturnCallback(function ($data, $key) {
            $this->cache[$key] = $data;
            return true;
        });
        $cache->method('load')->willReturnCallback(fn($key) => $this->cache[$key] ?? false);
        $this->pending = new PendingAuthorization($cache);

        $manager = $this->createMock(CookieManagerInterface::class);
        $manager->method('getCookie')->willReturnCallback(fn($name) => $this->cookies[$name] ?? null);
        $manager->method('setPublicCookie')->willReturnCallback(function ($name, $value) {
            $this->cookies[$name] = $value;
        });
        $manager->method('deleteCookie')->willReturnCallback(function ($name) {
            unset($this->cookies[$name]);
        });
        $public = $this->createMock(PublicCookieMetadata::class);
        foreach (['setDuration', 'setPath', 'setHttpOnly', 'setSameSite', 'setSecure'] as $method) {
            $public->method($method)->willReturnSelf();
        }
        $plain = $this->createMock(CookieMetadata::class);
        $plain->method('setPath')->willReturnSelf();
        $factory = $this->createMock(CookieMetadataFactory::class);
        $factory->method('createPublicCookieMetadata')->willReturn($public);
        $factory->method('createCookieMetadata')->willReturn($plain);
        $this->cookie = new PendingConsentCookie($manager, $factory, $this->pending, $this->createMock(Request::class));
    }

    private function openConsentUrl(string $id, bool $loggedIn, bool $blockedBy2fa = false, bool $loginPost = true): void
    {
        $request = $this->createMock(Request::class);
        $request->method('isPost')->willReturn($loginPost);
        $request->method('getPost')->willReturn($loginPost ? ['username' => 'a'] : null);
        $request->method('getParam')->with('request')->willReturn($id);
        $session = $this->createMock(AuthSession::class);
        $session->method('isLoggedIn')->willReturn($loggedIn);
        $flag = $this->createMock(ActionFlag::class);
        $flag->method('get')->willReturn($blockedBy2fa);
        (new RememberPendingConsent($request, $session, $flag, $this->cookie))->execute(new Observer());
    }

    private function startupPage(bool $allowed = true): string
    {
        $auth = $this->createMock(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturn($allowed);
        return (new ResumeConsentAfterLogin($this->cookie, $auth))->afterGetStartupPageUrl($this->createMock(Url::class), 'admin/dashboard');
    }

    public function testConsentResumesOnceAfterLoginAnd2fa(): void
    {
        $id = $this->pending->save(['client_id' => 'c1']);

        $this->openConsentUrl($id, false);
        $this->assertSame('scandiweb_mcp/oauth/authorize/request/' . $id, $this->startupPage());

        $this->cookie->forget();
        $this->assertSame('admin/dashboard', $this->startupPage(), 'once shown, the startup page is the dashboard again');
    }

    public function testRememberedWhen2faRedirectsAwayFromTheConsentScreen(): void
    {
        $id = $this->pending->save(['client_id' => 'c1']);

        $this->openConsentUrl($id, true, true);

        $this->assertSame('scandiweb_mcp/oauth/authorize/request/' . $id, $this->startupPage());
    }

    public function testNotRememberedWhenTheConsentScreenIsShownRightAway(): void
    {
        $id = $this->pending->save(['client_id' => 'c1']);

        $this->openConsentUrl($id, true);

        $this->assertSame([], $this->cookies);
        $this->assertSame('admin/dashboard', $this->startupPage());
    }

    public function testOpeningTheLinkLoggedOutDoesNotPlantTheRequest(): void
    {
        $id = $this->pending->save(['client_id' => 'c1']);

        $this->openConsentUrl($id, false, false, false);

        $this->assertSame([], $this->cookies);
        $this->assertSame('admin/dashboard', $this->startupPage());
    }

    public function testUnknownOrForgedIdsAreNeverRemembered(): void
    {
        foreach (['0123456789abcdef0123456789abcdef', '../../admin/user', 'https://evil.test'] as $id) {
            $this->openConsentUrl($id, false);
        }
        $this->assertSame([], $this->cookies);
        $this->assertSame('admin/dashboard', $this->startupPage());
    }

    public function testExpiredRequestClearsTheCookie(): void
    {
        $id = $this->pending->save(['client_id' => 'c1']);
        $this->openConsentUrl($id, false);
        $this->cache = [];

        $this->assertSame('admin/dashboard', $this->startupPage());
        $this->assertSame([], $this->cookies);
    }

    public function testAdminWithoutConnectorPermissionIsNotSentToConsent(): void
    {
        $id = $this->pending->save(['client_id' => 'c1']);
        $this->openConsentUrl($id, false);

        $this->assertSame('admin/dashboard', $this->startupPage(false));
    }
}
