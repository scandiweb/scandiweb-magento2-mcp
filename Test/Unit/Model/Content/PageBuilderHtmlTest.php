<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Content;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Content\PageBuilderHtml;

class PageBuilderHtmlTest extends TestCase
{
    // Shape of Magento's own Page Builder output (as in a stock CMS block).
    private const PB = '<style>#html-body [data-pb-style=AB12CD3]{justify-content:flex-start;display:flex}</style>'
        . '<div data-content-type="row" data-appearance="contained" data-element="main">'
        . '<div data-enable-parallax="0" data-element="inner" data-pb-style="AB12CD3">'
        . '<div data-content-type="text" data-appearance="default" data-element="main"><p>Warm &amp; soft hoodies.</p></div>'
        . '<div data-content-type="html" data-appearance="default" data-element="main"><br/><img src="a.png"></div>'
        . '</div></div>';

    public function testDetectsPageBuilderAndGivesPlainText(): void
    {
        $this->assertTrue(PageBuilderHtml::isPageBuilder(self::PB));
        $this->assertFalse(PageBuilderHtml::isPageBuilder('<p>Plain <b>HTML</b></p>'));
        $this->assertFalse(PageBuilderHtml::isPageBuilder(null));
        $this->assertSame('Warm & soft hoodies.', PageBuilderHtml::plainText(self::PB));
        $this->assertSame("One\nTwo", PageBuilderHtml::plainText('<p>One</p><p>Two</p>'));
        $this->assertSame(3, PageBuilderHtml::elementCount(self::PB));
    }

    public function testUnbalancedTags(): void
    {
        $this->assertNull(PageBuilderHtml::unbalancedTag(self::PB));
        $this->assertSame('<div>', PageBuilderHtml::unbalancedTag('<div><p>x</p>'));
        $this->assertSame('</span>', PageBuilderHtml::unbalancedTag('<div>x</span></div>'));
        $this->assertNull(PageBuilderHtml::unbalancedTag('<p>a<br>b<img src="x"/></p><!-- <div> --><style>div>p{}</style>'));
    }

    public function testNoWarningWhenThePageBuilderStructureIsKept(): void
    {
        $edited = str_replace('Warm &amp; soft hoodies.', 'Cosy hoodies for winter.', self::PB);
        $this->assertSame([], PageBuilderHtml::warnings('description', self::PB, $edited));
        $this->assertSame([], PageBuilderHtml::warnings('description', '<p>old</p>', 'new text'), 'not Page Builder before');
        $this->assertSame([], PageBuilderHtml::warnings('description', self::PB, null), 'clearing is visible in the diff');
    }

    public function testPlainTextOrPlainHtmlReplacingPageBuilderIsFlagged(): void
    {
        $w = PageBuilderHtml::warnings('description', self::PB, 'Just some text');
        $this->assertCount(1, $w);
        $this->assertStringContainsString('plain text replaces Page Builder content', $w[0]);
        $this->assertStringContainsString('layout', $w[0]);
        $w = PageBuilderHtml::warnings('description', self::PB, '<p>Some <b>HTML</b></p>');
        $this->assertStringContainsString('HTML without Page Builder markup', $w[0]);
        $w = PageBuilderHtml::warnings('description', self::PB, 'text', true);
        $this->assertStringContainsString('from All Store Views', $w[0]);
    }

    public function testBrokenPageBuilderIsFlagged(): void
    {
        $unbalanced = substr(self::PB, 0, -6);
        $this->assertStringContainsString('unbalanced tags', implode(' ', PageBuilderHtml::warnings('description', self::PB, $unbalanced)));
        $fewer = str_replace('<div data-content-type="html" data-appearance="default" data-element="main"><br/><img src="a.png"></div>', '', self::PB);
        $this->assertStringContainsString('1 of 3 Page Builder elements', implode(' ', PageBuilderHtml::warnings('description', self::PB, $fewer)));
        $noStyle = preg_replace('#<style>.*?</style>#', '', self::PB);
        $this->assertStringContainsString('<style> block', implode(' ', PageBuilderHtml::warnings('description', self::PB, $noStyle)));
    }
}
