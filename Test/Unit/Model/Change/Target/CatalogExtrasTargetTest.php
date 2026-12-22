<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use Magento\Catalog\Api\ProductAttributeOptionManagementInterface;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Catalog\Model\ResourceModel\Product\Link as LinkResource;
use Magento\Eav\Api\Data\AttributeOptionInterfaceFactory;
use Magento\Eav\Model\Entity\Attribute\Source\Table;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Catalog\ProductPageCache;
use Scandiweb\Mcp\Model\Catalog\Reviews;
use Scandiweb\Mcp\Model\Change\Target\AttributeOptionTarget;
use Scandiweb\Mcp\Model\Change\Target\ProductLinksTarget;
use Scandiweb\Mcp\Model\Change\Target\ReviewStatusTarget;

class CatalogExtrasTargetTest extends TestCase
{
    private function select(): Select
    {
        $select = $this->createMock(Select::class);
        foreach (['from', 'join', 'joinLeft', 'where', 'group', 'order'] as $m) {
            $select->method($m)->willReturnSelf();
        }
        return $select;
    }

    private function links(?LinkResource $links = null): ProductLinksTarget
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($this->select());
        $db->method('fetchRow')->willReturn(['entity_id' => 5, 'link_id' => 77]);
        $db->method('fetchCol')->willReturn(['B', 'C']);
        $resource = $this->createMock(ProductResource::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getProductsIdsBySkus')->willReturnCallback(static fn(array $skus) => array_intersect_key(['B' => 2, 'C' => 3, 'D' => 4], array_flip($skus)));
        return new ProductLinksTarget($resource, $links ?? $this->createMock(LinkResource::class), $this->createMock(ProductPageCache::class));
    }

    public function testLinksKeepTheGivenOrderAndDropTheOthers(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($this->select());
        $db->method('fetchPairs')->willReturn([100 => '2', 101 => '3']);
        $links = $this->createMock(LinkResource::class);
        $links->method('getConnection')->willReturn($db);
        $links->expects($this->once())->method('deleteProductLink')->with(101);
        $links->expects($this->once())->method('saveProductLinks')->with(77, [4 => ['position' => 1], 2 => ['position' => 2]], ProductLinksTarget::KINDS['up_sell']);
        $this->links($links)->apply('A', null, ['up_sell' => "D\nB"]);
    }

    public function testLinksRefuseUnknownSkuAndItself(): void
    {
        $target = $this->links();
        $this->assertSame("B\nC", $target->load('A', null)['values']['related']);
        $this->assertSame([], $target->check([], ['related' => "B\nD"]));
        try {
            $target->check([], ['related' => "B\nNOPE"]);
            $this->fail('unknown SKU accepted');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('NOPE', $e->getMessage());
        }
        $this->expectExceptionMessage('itself');
        $target->check([], ['related' => 'a']);
    }

    private function options(int $used = 0, ?ProductAttributeOptionManagementInterface $management = null): AttributeOptionTarget
    {
        $source = $this->createMock(Table::class);
        $source->method('getAllOptions')->willReturn([['value' => 1, 'label' => 'Red']]);
        $attribute = $this->createMock(Attribute::class);
        $attribute->method('getFrontendInput')->willReturn('select');
        $attribute->method('getSource')->willReturn($source);
        $attribute->method('getAttributeCode')->willReturn('color');
        $repository = $this->createMock(ProductAttributeRepositoryInterface::class);
        $repository->method('get')->willReturn($attribute);
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($this->select());
        $db->method('fetchOne')->willReturn((string)$used);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        return new AttributeOptionTarget($repository, $management ?? $this->createMock(ProductAttributeOptionManagementInterface::class), $this->createMock(AttributeOptionInterfaceFactory::class), $resource);
    }

    public function testNewOptionIsPreparedAndExistingLabelRefused(): void
    {
        $this->assertSame(['Blue'], $this->options()->prepare(['attribute_code' => 'color', 'labels' => [' Blue ']])['payload']['params']['labels']);
        $this->expectExceptionMessage('already has: red');
        $this->options()->prepare(['attribute_code' => 'color', 'labels' => ['red']]);
    }

    public function testOptionInUseIsNotDeletedOnRevert(): void
    {
        $management = $this->createMock(ProductAttributeOptionManagementInterface::class);
        $management->expects($this->never())->method('delete');
        $this->expectExceptionMessage('used by products');
        $this->options(2, $management)->revertAction(['params' => ['attribute_code' => 'color']], ['options' => ['Blue' => 9]]);
    }

    public function testReviewStatusIsChecked(): void
    {
        $target = new ReviewStatusTarget($this->createMock(Reviews::class), $this->createMock(ProductPageCache::class));
        $this->assertSame('approved', $target->validateValue('status', 'approved'));
        $this->expectException(LocalizedException::class);
        $target->validateValue('status', 'deleted');
    }
}
