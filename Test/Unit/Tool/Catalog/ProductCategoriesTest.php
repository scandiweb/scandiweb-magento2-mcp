<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Tool\Catalog;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\Target\ProductCategoriesTarget;
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Catalog\ProductCategories;

class ProductCategoriesTest extends TestCase
{
    private array $proposed = [];

    private function tool(string $current): ProductCategories
    {
        $changes = $this->createMock(ChangeService::class);
        $changes->method('propose')->willReturnCallback(function (...$args) {
            $this->proposed[] = $args[5];
            return ['change_id' => 'x'];
        });
        $target = $this->createMock(ProductCategoriesTarget::class);
        $target->method('load')->willReturn(['label' => 'x', 'values' => ['category_ids' => $current]]);
        return new ProductCategories($changes, $this->createMock(TargetPool::class), $this->createMock(McpTokenUserContext::class), $this->createMock(Config::class), $target);
    }

    public function testAddRemoveAndSetBuildTheSortedFullList(): void
    {
        $this->assertFalse($this->tool('3,15')->invoke(['sku' => 'A', 'add' => [22, 3], 'remove' => [15]])->failed());
        $this->assertFalse($this->tool('3,15')->invoke(['sku' => 'A', 'set' => []])->failed());
        $this->assertSame([['category_ids' => '3,22'], ['category_ids' => '']], $this->proposed);
    }

    public function testSetAndAddTogetherAreRefused(): void
    {
        $this->assertTrue($this->tool('3')->invoke(['sku' => 'A', 'set' => [4], 'add' => [5]])->failed());
        $this->assertTrue($this->tool('3')->invoke(['sku' => 'A'])->failed());
    }

    public function testJoinAndSplit(): void
    {
        $this->assertSame('3,15,22', ProductCategoriesTarget::join(['22', 3, 15, 3, 0]));
        $this->assertSame([], ProductCategoriesTarget::split(''));
        $this->assertSame([3, 15], ProductCategoriesTarget::split('3,15'));
    }
}
