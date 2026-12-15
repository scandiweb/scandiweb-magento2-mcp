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
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Catalog\CategoryBulkUpdate;
use Scandiweb\Mcp\Tool\Catalog\CategoryUpdate;

class CategoryUrlKeyToolsTest extends TestCase
{
    private array $proposed = [];

    private function deps(): array
    {
        $changes = $this->createMock(ChangeService::class);
        $changes->method('propose')->willReturnCallback(function (...$args) {
            $this->proposed[] = ['propose', $args[4], $args[5]];
            return ['change_id' => 1];
        });
        $changes->method('proposeBatch')->willReturnCallback(function (...$args) {
            $this->proposed[] = ['proposeBatch', $args[4]];
            return ['change_id' => 2];
        });
        return [$changes, $this->createMock(TargetPool::class), $this->createMock(McpTokenUserContext::class), $this->createMock(Config::class)];
    }

    public function testSingleUpdateAllowsStoreViewUrlKeysAndRefusesAnEmptyDefaultKey(): void
    {
        $tool = new CategoryUpdate(...$this->deps());
        $this->assertFalse($tool->invoke(['category_id' => 10, 'store_id' => 2, 'changes' => ['url_key' => 'men-uk']])->failed());
        $this->assertFalse($tool->invoke(['category_id' => 10, 'store_id' => 2, 'changes' => ['url_key' => '']])->failed(), 'empty = Use Default Value');
        foreach ([['category_id' => 10, 'changes' => ['url_key' => ' ']], ['category_id' => 10, 'store_id' => 0, 'changes' => ['url_key' => null]]] as $arguments) {
            $outcome = $tool->invoke($arguments);
            $this->assertTrue($outcome->failed());
            $this->assertSame('The URL key for All Store Views cannot be empty.', $outcome->failureText());
        }
        $this->assertSame([['propose', 2, ['url_key' => 'men-uk']], ['propose', 2, ['url_key' => '']]], $this->proposed);
    }

    public function testBulkUpdateAllowsStoreViewUrlKeysAndRefusesAnEmptyDefaultKey(): void
    {
        $tool = new CategoryBulkUpdate(...$this->deps());
        $this->assertFalse($tool->invoke(['rows' => [
            ['category_id' => 10, 'store_id' => 2, 'changes' => ['url_key' => 'men-uk']],
            ['category_id' => 11, 'store_id' => 2, 'changes' => ['url_key' => '']],
            ['category_id' => 12, 'changes' => ['url_key' => 'kids']],
        ]])->failed());
        $this->assertSame([['proposeBatch', [
            ['ref' => '10@2', 'changes' => ['url_key' => 'men-uk']],
            ['ref' => '11@2', 'changes' => ['url_key' => '']],
            ['ref' => '12', 'changes' => ['url_key' => 'kids']],
        ]]], $this->proposed);
        $outcome = $tool->invoke(['rows' => [['category_id' => 10, 'store_id' => 2, 'changes' => ['url_key' => 'men-uk']], ['category_id' => 11, 'changes' => ['url_key' => '']]]]);
        $this->assertTrue($outcome->failed());
        $this->assertSame('Category 11: the URL key for All Store Views cannot be empty.', $outcome->failureText());
        $this->assertCount(1, $this->proposed);
    }
}
