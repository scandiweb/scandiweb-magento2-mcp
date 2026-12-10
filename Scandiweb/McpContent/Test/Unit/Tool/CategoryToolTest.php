<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_McpContent
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\McpContent\Test\Unit\Tool;

use Magento\Catalog\Api\CategoryLinkRepositoryInterface;
use Magento\Catalog\Api\CategoryManagementInterface;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterfaceFactory;
use Magento\Catalog\Api\Data\CategoryProductLinkInterfaceFactory;
use Magento\Catalog\Model\Category;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Framework\Acl;
use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Api\AuthContextInterface;
use Scandiweb\McpContent\Tool\CategoryTool;

/**
 * upload_image: only image attributes can be set, and an upload can never
 * replace a file that already exists.
 */
class CategoryToolTest extends TestCase
{
    /** 1x1 transparent PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    /** @var WriteInterface&MockObject */
    private $mediaDir;

    /** @var Category&MockObject */
    private $category;

    /** @var string[] */
    private array $writtenPaths = [];

    /** @var array<string,string> */
    private array $attributeInputs = ['image' => 'image', 'name' => 'text', 'url_key' => 'text', 'is_active' => 'select'];

    private CategoryTool $tool;

    protected function setUp(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('isAllowed')->willReturn(true);
        $aclBuilder = $this->createMock(AclBuilder::class);
        $aclBuilder->method('getAcl')->willReturn($acl);

        $this->mediaDir = $this->createMock(WriteInterface::class);
        $this->mediaDir->method('writeFile')->willReturnCallback(function ($path) {
            $this->writtenPaths[] = (string)$path;

            return 1;
        });
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturn($this->mediaDir);

        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(1);
        $store->method('getBaseUrl')->willReturn('https://store.example/');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $this->category = $this->createMock(Category::class);
        $this->category->method('getId')->willReturn(12);
        $repository = $this->createMock(CategoryRepositoryInterface::class);
        $repository->method('get')->willReturn($this->category);
        $repository->method('save')->willReturn($this->category);

        $eavConfig = $this->createMock(EavConfig::class);
        $eavConfig->method('getAttribute')->willReturnCallback(function ($entityType, $code) {
            $attribute = $this->createMock(AbstractAttribute::class);
            $attribute->method('getId')->willReturn(isset($this->attributeInputs[$code]) ? 5 : null);
            $attribute->method('getFrontendInput')->willReturn($this->attributeInputs[$code] ?? null);

            return $attribute;
        });

        $this->tool = new CategoryTool(
            $aclBuilder,
            $this->createMock(Registry::class),
            $this->createMock(ModuleManager::class),
            $this->createMock(ObjectManagerInterface::class),
            $repository,
            $this->createMock(CategoryInterfaceFactory::class),
            $this->createMock(CategoryManagementInterface::class),
            $this->createMock(CategoryLinkRepositoryInterface::class),
            $this->createMock(CategoryProductLinkInterfaceFactory::class),
            $filesystem,
            $storeManager,
            $eavConfig
        );

        $auth = $this->createMock(AuthContextInterface::class);
        $auth->method('getAdminRoleId')->willReturn(3);
        $auth->method('getAdminUserId')->willReturn(7);
        $this->tool->setAuthContext($auth);
    }

    /**
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    private function upload(array $override = []): array
    {
        return $this->tool->execute(array_merge(
            ['action' => 'upload_image', 'category_id' => 12, 'image_base64' => self::PNG],
            $override
        ));
    }

    public function testDefaultsToTheImageAttribute(): void
    {
        $this->category->expects($this->once())->method('setData')
            ->with('image', $this->matchesRegularExpression('#^/media/catalog/category/category_12_[0-9a-f]{12}\.png$#'));

        $result = $this->upload();

        $this->assertTrue($result['success']);
        $this->assertCount(1, $this->writtenPaths);
    }

    /**
     * @dataProvider nonImageAttributeProvider
     */
    public function testRefusesAttributesThatAreNotImages(string $attributeCode): void
    {
        $this->category->expects($this->never())->method('setData');

        $result = $this->upload(['attribute_code' => $attributeCode]);

        $this->assertFalse($result['success']);
        $this->assertSame([], $this->writtenPaths, 'nothing is written to media for a refused upload');
    }

    public static function nonImageAttributeProvider(): array
    {
        return [
            'text attribute'       => ['name'],
            'url key'              => ['url_key'],
            'flag attribute'       => ['is_active'],
            'structural field'     => ['path'],
            'unknown attribute'    => ['does_not_exist'],
            'not an attribute code' => ['image; DROP'],
            'uppercase'            => ['Image'],
            'trailing newline'     => ["image\n"],
        ];
    }

    public function testCallerSuppliedFilenameAlwaysGetsAUniqueSuffix(): void
    {
        $this->upload(['filename' => 'hero-banner.png']);
        $this->upload(['filename' => 'hero-banner.png']);

        $this->assertCount(2, $this->writtenPaths);
        foreach ($this->writtenPaths as $path) {
            $this->assertMatchesRegularExpression('#^catalog/category/hero-banner_[0-9a-f]{12}\.png$#', $path);
        }
        $this->assertNotSame($this->writtenPaths[0], $this->writtenPaths[1], 'the same name never maps to the same file');
    }

    /**
     * @dataProvider hostileFilenameProvider
     */
    public function testFilenameCannotLeaveTheCategoryMediaDirectoryOrChangeTheExtension(string $filename): void
    {
        $this->upload(['filename' => $filename]);

        $this->assertCount(1, $this->writtenPaths);
        $this->assertMatchesRegularExpression('#^catalog/category/[A-Za-z0-9_-]+\.png$#', $this->writtenPaths[0]);
    }

    public static function hostileFilenameProvider(): array
    {
        return [
            'traversal'        => ['../../../pub/index'],
            'absolute path'    => ['/etc/passwd'],
            'php extension'    => ['shell.php'],
            'double extension' => ['shell.php.png'],
            'null byte'        => ["logo\0.php"],
            'very long'        => [str_repeat('a', 500)],
        ];
    }

    public function testNonImagePayloadIsRejected(): void
    {
        $result = $this->upload(['image_base64' => base64_encode('<?php echo 1;')]);

        $this->assertFalse($result['success']);
        $this->assertSame([], $this->writtenPaths);
    }
}
