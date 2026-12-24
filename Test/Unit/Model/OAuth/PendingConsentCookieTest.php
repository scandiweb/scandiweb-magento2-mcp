<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\OAuth;

use Magento\Framework\App\Request\Http as Request;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\CookieManagerInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\OAuth\PendingAuthorization;
use Scandiweb\Mcp\Model\OAuth\PendingConsentCookie;

class PendingConsentCookieTest extends TestCase
{
    /** @dataProvider requests */
    public function testLoginOnTheConsentUrlResumesInTheSameRequest(bool $post, string $action, string $id, ?string $cookie, ?string $expected): void
    {
        $request = $this->createMock(Request::class);
        $request->method('isPost')->willReturn($post);
        $request->method('getFullActionName')->willReturn($action);
        $request->method('getParam')->willReturn($id);
        $cookies = $this->createMock(CookieManagerInterface::class);
        $cookies->method('getCookie')->willReturn($cookie);
        $pending = $this->createMock(PendingAuthorization::class);
        $pending->method('load')->willReturnCallback(fn($i) => in_array($i, ['new', 'old'], true) ? ['client_id' => 'c'] : null);

        $subject = new PendingConsentCookie($cookies, $this->createMock(CookieMetadataFactory::class), $pending, $request);
        $this->assertSame($expected, $subject->pendingId());
    }

    public static function requests(): array
    {
        $consent = 'scandiweb_mcp_oauth_authorize';
        return [
            'login on the consent URL' => [true, $consent, 'new', null, 'new'],
            'the request wins over an older cookie' => [true, $consent, 'new', 'old', 'new'],
            'opening the link is not enough' => [false, $consent, 'new', null, null],
            'login on another page' => [true, 'adminhtml_auth_login', 'new', null, null],
            'unknown request' => [true, $consent, 'expired', null, null],
            'after 2FA the cookie counts' => [false, 'adminhtml_index_index', '', 'old', 'old'],
        ];
    }
}
