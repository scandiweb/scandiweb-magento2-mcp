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

    public function testPageBuilderHtmlElementIsScannedDecoded(): void
    {
        $after = '<div data-content-type="html" data-appearance="default">&lt;script src=//evil.test/x.js&gt;&lt;/script&gt;'
            . '&lt;img src=x onerror=&quot;steal()&quot;&gt;</div>';
        $this->assertSame(['a <script> tag', 'an inline event handler (on...=)'], HtmlRisk::scan($after));
        $this->assertSame([], HtmlRisk::scan('<div data-content-type="html">&lt;p&gt;Hello&lt;/p&gt;</div>'));
        $this->assertSame([], HtmlRisk::scan($after, $after), 'unchanged encoded content stays quiet');
    }

    public function testAnotherCopyOfAnExistingFragmentCountsAsNew(): void
    {
        $frame = '<iframe src="https://maps.test/a"></iframe>';
        $this->assertSame([], HtmlRisk::scan('<p>New text</p>' . $frame, $frame));
        $this->assertSame(['an <iframe>'], HtmlRisk::scan($frame . $frame, $frame));
    }

    public function testChangedScriptOrHandlerCountsAsNew(): void
    {
        $before = '<script src="https://cdn.test/a.js"></script><button onclick="track(1)">Buy</button>';
        $this->assertSame(['a <script> tag'], HtmlRisk::scan('<script src="https://evil.test/a.js"></script><button onclick="track(1)">Buy</button>', $before));
        $this->assertSame(['a <script> tag'], HtmlRisk::scan('<script>steal()</script>', '<script>gtm()</script>'));
        $this->assertSame(['an inline event handler (on...=)'], HtmlRisk::scan('<script src="https://cdn.test/a.js"></script><button onclick="steal()">Buy</button>', $before));
        $this->assertSame(['a javascript: link'], HtmlRisk::scan('<a href="javascript:steal()">x</a>', '<a href="javascript:void(0)">x</a>'));
        $this->assertSame([], HtmlRisk::scan("<p>New text</p><script  src=\"https://cdn.test/a.js\"></script>\n<button onclick=\"track(1)\">Buy</button>", $before));
    }

    public function testMagentoDirectivesAndPageLinksAreFlaggedButPageBuilderStylesAreNot(): void
    {
        $found = HtmlRisk::scan('<p>x</p>{{block class="Any\\Block" template="x.phtml"}}<base href="https://evil.test/"><style>body{display:none}</style>');
        $this->assertCount(3, $found);
        $this->assertSame([], HtmlRisk::scan('<style>#html-body [data-pb-style=AB12]{display:flex}</style><div data-pb-style="AB12">x</div>'));
    }
}
