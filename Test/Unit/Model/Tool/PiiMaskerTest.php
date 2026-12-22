<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Tool;

use Magento\Framework\AuthorizationInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

class PiiMaskerTest extends TestCase
{
    private function masker(bool $allowed): PiiMasker
    {
        $auth = $this->createMock(AuthorizationInterface::class);
        $auth->method('isAllowed')->with('Scandiweb_Mcp::pii')->willReturn($allowed);
        return new PiiMasker($auth, $this->createMock(\Scandiweb\Mcp\Model\Privacy\CustomerDataGuard::class));
    }

    public function testMasksWithoutPermission(): void
    {
        $m = $this->masker(false);
        $this->assertSame('j***@e***.com', $m->email('john.smith@example.com'));
        $this->assertSame('J. S.', $m->name('John Smith'));
        $this->assertSame('***67', $m->phone('+371 2345 4567'));
        $address = $m->address(['street' => ['Brivibas 1'], 'city' => 'Riga', 'country_id' => 'LV', 'telephone' => '123']);
        $this->assertSame(['city' => 'Riga', 'region' => null, 'country_id' => 'LV', 'masked' => true], $address);
    }

    public function testShowsWithPermission(): void
    {
        $m = $this->masker(true);
        $this->assertSame('john.smith@example.com', $m->email('john.smith@example.com'));
        $this->assertSame('John Smith', $m->name('John Smith'));
    }

    public function testTextRedactsSecretsAlwaysAndEmailsWithoutPii(): void
    {
        $line = 'login john@example.com password=hunter2 "api_key":"abc123" Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N '
            . 'url https://user:pw@host.test/x card 4111 1111 1111 1111 order 000012345 [secret] => s3 smcp_abcdefghijklmnop';
        $out = $this->masker(false)->text($line);
        foreach (['hunter2', 'abc123', 'eyJhbGci', 'user:pw', '4111 1111', 's3 ', 'smcp_abcdef', 'john@'] as $leak) {
            $this->assertStringNotContainsString($leak, $out, $out);
        }
        $this->assertStringContainsString('j***@e***.com', $out);
        $this->assertStringContainsString('000012345', $out);
        $this->assertStringContainsString('[card]', $out);
        $withPii = $this->masker(true)->text($line);
        $this->assertStringContainsString('john@example.com', $withPii);
        $this->assertStringNotContainsString('hunter2', $withPii);
        $this->assertSame('token expired at 2026-12-14 10:00:00', $this->masker(false)->text('token expired at 2026-12-14 10:00:00'));
    }

    public function testCommentHidesPhonesUnlessTheRoleMaySeePii(): void
    {
        $text = 'Anna called from +44 7700 900123 on 2026-12-14, mail anna@shop.lv, refund 25.50';
        $out = $this->masker(false)->comment($text);
        $this->assertSame('Anna called from [number] on 2026-12-14, mail a***@s***.lv, refund 25.50', $out);
        $this->assertSame($text, $this->masker(true)->comment($text));
    }

    public function testAnonymousTextRemovesPersonalDataEvenForPiiRoles(): void
    {
        $text = 'Call Anna at +371 2000 0000 or 20000000, mail anna.b@shop.lv, customer 1234567890, password=hunter2, '
            . 'orders from 2026-01-15 over 250 EUR';
        foreach ([false, true] as $allowed) {
            $out = $this->masker($allowed)->anonymousText($text);
            foreach (['2000 0000', '20000000', 'anna.b@', '1234567890', 'hunter2'] as $leak) {
                $this->assertStringNotContainsString($leak, $out, $out);
            }
            $this->assertStringContainsString('2026-01-15', $out);
            $this->assertStringContainsString('250 EUR', $out);
        }
        $this->assertSame(20, mb_strlen($this->masker(true)->anonymousText(str_repeat('a', 900), 20)));
    }
}
