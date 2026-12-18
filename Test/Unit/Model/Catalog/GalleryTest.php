<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Catalog;

use Magento\Catalog\Api\Data\ProductAttributeMediaGalleryEntryInterfaceFactory;
use Magento\Catalog\Api\ProductAttributeMediaGalleryManagementInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Action;
use Magento\Catalog\Model\Product\Gallery\Processor;
use Magento\Catalog\Model\Product\Media\Config as MediaConfig;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\Api\Data\ImageContentInterfaceFactory;
use Magento\Framework\Filesystem;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Catalog\Gallery;
use Scandiweb\Mcp\Model\Catalog\ProductPageCache;

class GalleryTest extends TestCase
{
    public function testRoleChangeCleansThePageCacheOfTheProduct(): void
    {
        $action = $this->createMock(Action::class);
        $action->expects($this->once())->method('updateAttributes')->with([5], ['image' => 'a.jpg', 'thumbnail' => 'no_selection'], 0);
        $scope = $this->createMock(CatalogScope::class);
        $scope->method('run')->willReturnCallback(fn($fn) => $fn());
        $cache = $this->createMock(ProductPageCache::class);
        $cache->expects($this->once())->method('clean')->with([5]);
        $gallery = new Gallery(
            $this->createMock(ProductAttributeMediaGalleryManagementInterface::class),
            $this->createMock(ProductAttributeMediaGalleryEntryInterfaceFactory::class),
            $this->createMock(ImageContentInterfaceFactory::class),
            $this->createMock(ProductRepositoryInterface::class),
            $this->createMock(ProductResource::class),
            $action,
            $this->createMock(MediaConfig::class),
            $this->createMock(Filesystem::class),
            $scope,
            $this->createMock(Processor::class),
            $cache,
            $this->getMockBuilder(\Magento\Framework\Api\Data\VideoContentInterfaceFactory::class)->disableOriginalConstructor()->getMock()
        );
        $gallery->setRoles(5, ['image' => 'a.jpg', 'thumbnail' => null]);
    }
}
