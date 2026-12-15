<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Change\Target\CacheFlushTarget;
use Scandiweb\Mcp\Model\Health\StoreHealth;

class CacheFlushTargetTest extends TestCase
{
    private array $cleaned = [];

    private function target(): CacheFlushTarget
    {
        $health = $this->createMock(StoreHealth::class);
        $health->method('caches')->willReturn([
            'config' => ['id' => 'config', 'label' => 'Configuration', 'enabled' => true, 'invalidated' => true],
            'full_page' => ['id' => 'full_page', 'label' => 'Page Cache', 'enabled' => true, 'invalidated' => false],
            'eav' => ['id' => 'eav', 'label' => 'EAV', 'enabled' => false, 'invalidated' => false],
        ]);
        $health->method('cacheTypeIds')->willReturn(['config', 'full_page', 'eav']);
        $health->method('cleanCacheType')->willReturnCallback(function (string $t) {
            $this->cleaned[] = $t;
        });
        return new CacheFlushTarget($health);
    }

    public function testInvalidatedOnly(): void
    {
        $p = $this->target()->prepare([], true);
        $this->assertSame(['config'], $p['payload']['types']);
        $this->assertStringContainsString('Cannot be undone', implode(' ', $p['payload']['what_happens']));
    }

    public function testWarnsAboutFullPageAndDisabled(): void
    {
        $text = implode(' ', $this->target()->prepare(['full_page', 'eav'], false)['payload']['what_happens']);
        $this->assertStringContainsString('Full page cache', $text);
        $this->assertStringContainsString('Disabled', $text);
    }

    public function testUnknownTypeAndEmptyRefused(): void
    {
        try {
            $this->target()->prepare(['nope'], false);
            $this->fail('unknown type accepted');
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            $this->assertStringContainsString('Unknown cache type: nope', $e->getMessage());
        }
        $this->expectExceptionMessage('Give the cache types');
        $this->target()->prepare([], false);
    }

    public function testExecuteCleansListedTypes(): void
    {
        $out = $this->target()->execute(['types' => ['config', 'full_page']]);
        $this->assertSame(['config', 'full_page'], $this->cleaned);
        $this->assertSame(['config', 'full_page'], $out['flushed']);
    }
}
