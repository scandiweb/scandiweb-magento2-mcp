<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Change\HtmlRisk;

class HtmlRiskTest extends TestCase
{
    public function testFlagsActiveContent(): void
    {
        $found = HtmlRisk::scan('<p>x</p><script>alert(1)</script><img src=x onerror=alert(1)><a href="javascript:void(0)">');
        $this->assertCount(3, $found);
    }

    public function testPlainHtmlIsQuiet(): void
    {
        $this->assertSame([], HtmlRisk::scan('<p class="online">Sale <b>now</b>, 10% off</p>'));
    }

    public function testExistingScriptIsNotReportedAgain(): void
    {
        $before = '<script>gtm()</script><p>old</p>';
        $this->assertSame([], HtmlRisk::scan('<script>gtm()</script><p>new</p>', $before));
        $this->assertCount(1, HtmlRisk::scan('<script>gtm()</script><script>x()</script>', $before));
    }
}
