<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use Magento\Catalog\Api\Data\ProductAttributeMediaGalleryEntryInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Catalog\Gallery;
use Scandiweb\Mcp\Model\Catalog\ImageFetcher;
use Scandiweb\Mcp\Model\Change\Target\ProductImageAddTarget;
use Scandiweb\Mcp\Model\Change\Target\ProductImageRemoveTarget;

class ProductImageTargetsTest extends TestCase
{
    private array $roles = ['image' => '/a/old.jpg', 'small_image' => '/a/old.jpg', 'thumbnail' => '/a/old.jpg', 'swatch_image' => null];
    private array $entries = [];
    private string $bytes = 'v1';
    private array $removed = [];
    private array $setRoles = [];
    private array $added = [];

    private function entry(int $id, string $file): ProductAttributeMediaGalleryEntryInterface
    {
        $e = $this->createMock(ProductAttributeMediaGalleryEntryInterface::class);
        $e->method('getId')->willReturn($id);
        $e->method('getFile')->willReturn($file);
        $e->method('getLabel')->willReturn('Front');
        $e->method('getPosition')->willReturn(1);
        $e->method('isDisabled')->willReturn(false);
        return $e;
    }

    private function gallery(): Gallery
    {
        $g = $this->createMock(Gallery::class);
        $g->method('product')->willReturn(['id' => 5, 'sku' => 'S', 'name' => 'Shirt']);
        $g->method('entries')->willReturnCallback(fn() => $this->entries);
        $g->method('entry')->willReturnCallback(fn($sku, $id) => $this->entries[$id] ?? throw new LocalizedException(__('no image')));
        $g->method('roles')->willReturnCallback(fn() => $this->roles);
        $g->method('roleAttributes')->willReturn(['image', 'small_image', 'thumbnail', 'swatch_image']);
        $g->method('add')->willReturnCallback(function ($sku, $bytes, $mime, $name, $label, $pos, $hidden, $types) {
            $this->added[] = compact('label', 'pos', 'types');
            $this->entries[9] = $this->entry(9, '/n/new.png');
            foreach ($types as $t) {
                $this->roles[$t] = '/n/new.png';
            }
            return 9;
        });
        $g->method('remove')->willReturnCallback(function ($sku, $id) {
            $this->removed[] = $id;
            $file = $this->entries[$id]->getFile();
            unset($this->entries[$id]);
            foreach ($this->roles as $r => $f) {
                if ($f === $file) {
                    $this->roles[$r] = null;
                }
            }
        });
        $g->method('setRoles')->willReturnCallback(function ($id, $roles) {
            $this->setRoles[] = $roles;
            $this->roles = $roles + $this->roles;
        });
        $g->method('backup')->willReturn(Gallery::BACKUP_DIR . '/x.png');
        $g->method('readBackup')->willReturn(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
        return $g;
    }

    private function fetcher(): ImageFetcher
    {
        $f = $this->createMock(ImageFetcher::class);
        $f->method('fetch')->willReturnCallback(fn() => ['bytes' => $this->bytes, 'sha256' => hash('sha256', $this->bytes), 'size' => 2,
            'mime' => 'image/png', 'extension' => 'png', 'width' => 1, 'height' => 1]);
        return $f;
    }

    public function testAddRefusesADifferentFileAtApproval(): void
    {
        $t = new ProductImageAddTarget($this->gallery(), $this->fetcher());
        $p = $t->prepare(['sku' => 'S', 'url' => 'https://cdn.test/a.png', 'roles' => ['base']]);
        $this->bytes = 'v2';
        $this->expectExceptionMessage('not the same file as when it was proposed');
        $t->execute($p['payload']);
    }

    public function testAddRevertGivesRolesBack(): void
    {
        $t = new ProductImageAddTarget($this->gallery(), $this->fetcher());
        $p = $t->prepare(['sku' => 'S', 'url' => 'https://cdn.test/a.png', 'roles' => ['base', 'thumbnail']]);
        $result = json_decode((string)json_encode($t->execute($p['payload'])), true);
        $this->assertSame([['label' => null, 'pos' => 0, 'types' => ['image', 'thumbnail']]], $this->added);
        $this->assertSame('/n/new.png', $this->roles['image']);
        $note = $t->revertAction($p['payload'], $result)['note'];
        $this->assertSame([9], $this->removed);
        $this->assertSame(['image' => '/a/old.jpg', 'thumbnail' => '/a/old.jpg'], $this->setRoles[0]);
        $this->assertStringContainsString('Roles given back: image, thumbnail', $note);
    }

    public function testUnknownRoleRefused(): void
    {
        $this->expectExceptionMessage('Unknown image role "hero"');
        (new ProductImageAddTarget($this->gallery(), $this->fetcher()))->prepare(['sku' => 'S', 'url' => 'https://cdn.test/a.png', 'roles' => ['hero']]);
    }

    public function testRemoveKeepsACopyAndRevertAddsItBackWithItsRoles(): void
    {
        $this->entries = [4 => $this->entry(4, '/a/old.jpg')];
        $t = new ProductImageRemoveTarget($this->gallery());
        $p = $t->prepare(['sku' => 'S', 'entry_id' => 4]);
        $this->assertStringContainsString('image, small_image, thumbnail', $p['warnings'][0]);
        $result = json_decode((string)json_encode($t->execute($p['payload'])), true);
        $this->assertSame([4], $this->removed);
        $this->assertSame(['image', 'small_image', 'thumbnail'], $result['roles']);
        $this->roles['thumbnail'] = '/other.jpg';
        $note = $t->revertAction($p['payload'], $result)['note'];
        $this->assertSame(['image', 'small_image'], $this->added[0]['types']);
        $this->assertSame('Front', $this->added[0]['label']);
        $this->assertStringContainsString('Not given back (another image has it now): thumbnail', $note);
    }
}
