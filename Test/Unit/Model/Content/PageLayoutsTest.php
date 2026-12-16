<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Content;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Model\PageLayout\Config\BuilderInterface;
use Magento\Framework\View\PageLayout\Config;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Content\PageLayouts;

class PageLayoutsTest extends TestCase
{
    public function testOnlyTheStoreLayoutsAreAccepted(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getOptions')->willReturn(['1column' => '1 column', '2columns-left' => '2 columns with left bar']);
        $builder = $this->createMock(BuilderInterface::class);
        $builder->method('getPageLayoutsConfig')->willReturn($config);
        $layouts = new PageLayouts($builder);
        $this->assertSame('1column', $layouts->assert('1column'));
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('1column, 2columns-left');
        $layouts->assert('3columns');
    }
}
