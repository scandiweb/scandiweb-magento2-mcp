<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Grid;

use Magento\Framework\AuthorizationInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Grid\CellFormatter;
use Scandiweb\Mcp\Model\Privacy\CustomerDataGuard;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

class CellFormatterTest extends TestCase
{
    private function formatter(bool $hidden): CellFormatter
    {
        $guard = $this->createMock(CustomerDataGuard::class);
        $guard->method('isHidden')->willReturn($hidden);
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn(false);
        return new CellFormatter(new PiiMasker($authorization, $guard));
    }

    public function testPlainValues(): void
    {
        $f = $this->formatter(true);
        self::assertSame('Enabled', $f->format('1', ['1' => 'Enabled'], false));
        self::assertSame('A, B', $f->format('1,2', ['1' => 'A', '2' => 'B'], false));
        self::assertSame('Main Store', $f->format('<b>Main</b><br/>Store', [], false));
        self::assertSame('000000012345', $f->format('000000012345', [], false));
        self::assertSame('2026-12-24 05:34:50', $f->format('2026-12-24 05:34:50', [], false));
        self::assertNull($f->format('', [], false));
        self::assertNull($f->format(new \stdClass(), [], false));
    }

    public function testPersonalAndRawData(): void
    {
        self::assertSame('[hidden]', $this->formatter(true)->format('Jane', [], true));
        self::assertSame('[redacted]', $this->formatter(false)->format('Jane', [], true));
        self::assertSame('[raw data, not shown]', $this->formatter(true)->format('{"firstname":"Jane"}', [], false));
        self::assertStringNotContainsString('jane@', (string)$this->formatter(false)->format('Sent to jane@example.com', [], false));
        self::assertStringNotContainsString('29123456', (string)$this->formatter(true)->format('call +371 29123456', [], false));
    }

    public function testLongTextIsCut(): void
    {
        self::assertSame(301, mb_strlen((string)$this->formatter(true)->format(str_repeat('a ', 400), [], false)));
    }

    public function testProductCodesAreNotPhoneNumbers(): void
    {
        $f = $this->formatter(true);
        self::assertSame('0000000440998', $f->format('0000000440998', [], false, 'sku'));
        self::assertSame('0000000440998', $f->format('0000000440998', [], false, 'product_sku'));
        self::assertNotSame('0000000440998', $f->format('0000000440998', [], false, 'extra'));
    }
}
