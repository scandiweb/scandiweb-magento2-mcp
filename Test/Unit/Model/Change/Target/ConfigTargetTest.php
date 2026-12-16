<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Config\Model\Config\Structure;
use Magento\Config\Model\Config\TypePool;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeCodeResolver;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Change\Target\ConfigTarget;
use Scandiweb\Mcp\Model\StoreConfig\FieldResolver;

class ConfigTargetTest extends TestCase
{
    private ?\Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig = null;
    private array $writes = [];
    private ?string $locked = null;

    private function target(): ConfigTarget
    {
        $fields = $this->createMock(FieldResolver::class);
        $fields->method('resolve')->willReturn(['label' => 'Title', 'writable' => true, 'why_not' => null, 'resource' => null]);
        $fields->method('lockedReason')->willReturnCallback(fn() => $this->locked);
        $writer = $this->createMock(WriterInterface::class);
        $writer->method('save')->willReturnCallback(function (...$args) {
            $this->writes[] = ['save', ...$args];
        });
        $writer->method('delete')->willReturnCallback(function (...$args) {
            $this->writes[] = ['delete', ...$args];
        });
        return new ConfigTarget($fields, $this->createMock(ResourceConnection::class), $writer,
            $this->createMock(TypeListInterface::class), $this->createMock(ReinitableConfigInterface::class), $this->scopeConfig ?? $this->createMock(\Magento\Framework\App\Config\ScopeConfigInterface::class));
    }

    public function testAdviceShowsWhatShoppersSee(): void
    {
        $this->scopeConfig = $this->createMock(\Magento\Framework\App\Config\ScopeConfigInterface::class);
        $this->scopeConfig->method('getValue')->willReturn('Inherited');
        $target = $this->target();
        $ref = ConfigTarget::ref('general/store_information/name', 'stores', 2);
        $this->assertSame(['Not set at this scope now, so shoppers get the inherited value "Inherited".'], $target->advise($ref, null, ['value' => null], ['value' => 'New']));
        $this->assertSame(['Shoppers see "Inherited" now (another scope or config.php/env.php wins over the stored value).', 'After approval this scope inherits again from the parent scope.'],
            $target->advise($ref, null, ['value' => 'Stored'], ['value' => null]));
    }

    public function testEmptyValueIsSavedAndNullRemovesTheOverride(): void
    {
        $this->assertSame(['value' => 'config'], $this->target()->getFields());
        $this->target()->apply('general/store_information/name@stores:2', null, ['value' => '']);
        $this->target()->apply('general/store_information/name@stores:2', null, ['value' => null]);
        $this->assertSame([
            ['save', 'general/store_information/name', '', 'stores', 2],
            ['delete', 'general/store_information/name', 'stores', 2],
        ], $this->writes);
    }

    public function testLockedSettingIsNotWritten(): void
    {
        $this->locked = 'Locked in app/etc/env.php';
        try {
            $this->target()->apply('general/store_information/name@default:0', null, ['value' => 'Shop']);
            $this->fail('locked setting written');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('Locked in app/etc/env.php', $e->getMessage());
        }
        $this->assertSame([], $this->writes);
    }

    public function testLockedReasonAsksSettingCheckerWithTheScopeCode(): void
    {
        $checker = $this->createMock(SettingChecker::class);
        $checker->expects($this->exactly(2))->method('isReadOnly')
            ->willReturnCallback(fn($path, $scope, $code) => $scope === 'websites' && $code === 'uk');
        $codes = $this->createMock(ScopeCodeResolver::class);
        $codes->method('resolve')->willReturnCallback(fn($scope, $id) => $id === 2 ? 'uk' : 'base');
        $resolver = new FieldResolver($this->createMock(Structure::class), $this->createMock(TypePool::class), $checker, $codes);
        $this->assertStringContainsString('app/etc/env.php', (string)$resolver->lockedReason('general/locale/code', 'websites', 2));
        $this->assertNull($resolver->lockedReason('general/locale/code', 'default', 0));
    }
}
