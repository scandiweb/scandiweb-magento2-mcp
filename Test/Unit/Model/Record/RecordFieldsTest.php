<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Record;

use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Record\RecordCatalog;
use Scandiweb\Mcp\Model\Record\RecordFields;
use Scandiweb\Mcp\Model\Record\RecordPolicy;

interface BannerInterface
{
    public function getId();
    public function getBannerTitle(): ?string;
    public function setBannerTitle(?string $title): self;
    public function isActive(): bool;
    public function setIsActive(bool $active): self;
    public function getSortOrder(): int;
    public function setSortOrder(int $order): self;
    public function getStoreIds(): array;
    public function getOwner(): object;
    public function setOwner(\stdClass $owner): self;
}

class Banner implements BannerInterface
{
    public array $d = ['title' => 'A', 'active' => false, 'stores' => [0, 1]];
    public function getId() { return 5; }
    public function getBannerTitle(): ?string { return $this->d['title']; }
    public function setBannerTitle(?string $title): self { $this->d['title'] = $title; return $this; }
    public function isActive(): bool { return $this->d['active']; }
    public function setIsActive(bool $active): self { $this->d['active'] = $active; return $this; }
    public function getSortOrder(): int { return $this->d['order']; }
    public function setSortOrder(int $order): self { $this->d['order'] = $order; return $this; }
    public function getStoreIds(): array { return $this->d['stores']; }
    public function getOwner(): object { return new \stdClass(); }
    public function setOwner(\stdClass $owner): self { return $this; }
    public function getRawSecretColumn(): string { return 'raw'; }
}

interface BannerRepositoryInterface
{
    public function getById(int $id): BannerInterface;
    public function save(BannerInterface $banner);
    public function delete(BannerInterface $banner);
}

interface OnlyReadRepositoryInterface
{
    public function getById(int $id): BannerInterface;
}

class RecordFieldsTest extends TestCase
{
    public function testReadsOnlyWhatTheInterfaceDeclares(): void
    {
        self::assertSame(
            ['id' => 5, 'banner_title' => 'A', 'is_active' => false, 'sort_order' => null, 'store_ids' => [0, 1]],
            @(new RecordFields())->read(new Banner(), BannerInterface::class)
        );
    }

    public function testSetsWithTheDeclaredType(): void
    {
        $banner = new Banner();
        (new RecordFields())->set($banner, BannerInterface::class, ['banner_title' => 'B', 'is_active' => 1, 'sort_order' => '7']);
        self::assertSame(['title' => 'B', 'active' => true, 'stores' => [0, 1], 'order' => 7], $banner->d);
    }

    /** @dataProvider wrong */
    public function testRefusesWrongFieldsAndValues(string $field, mixed $value): void
    {
        $this->expectException(LocalizedException::class);
        (new RecordFields())->set(new Banner(), BannerInterface::class, [$field => $value]);
    }

    public static function wrong(): array
    {
        return [
            'no setter' => ['store_ids', [1]], 'id' => ['id', 9], 'object' => ['owner', []], 'unknown' => ['raw_secret_column', 'x'],
            'text as number' => ['sort_order', '7a'], 'empty number' => ['sort_order', null], 'list as text' => ['banner_title', ['x']], 'text as yes/no' => ['is_active', 'yes'],
        ];
    }

    public function testDescribesARepository(): void
    {
        $type = RecordCatalog::fromInterface(new \ReflectionClass(BannerRepositoryInterface::class), 'V_M/Banner', 'V_M');
        self::assertSame([BannerInterface::class, 'getById', false, true], [$type['entity'], $type['reader'], $type['search'], $type['delete']]);
        self::assertNull(RecordCatalog::fromInterface(new \ReflectionClass(OnlyReadRepositoryInterface::class), 'x', 'V_M'));
    }

    public function testSecretsAreNeverShown(): void
    {
        self::assertSame(
            ['title' => 'x', 'api_key' => '[secret, not shown]', 'more' => ['ftp_password' => '[secret, not shown]'], 'token' => null],
            RecordPolicy::withoutSecrets(['title' => 'x', 'api_key' => 'k', 'more' => ['ftp_password' => 'p'], 'token' => null])
        );
    }
}
