<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Compat;

use Magento\Framework\FlagManager;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Compat\Environment;
use Scandiweb\Mcp\Model\Compat\ModuleVersion;
use Scandiweb\Mcp\Model\Compat\ToolAvailability;
use Scandiweb\Mcp\Model\Telemetry\Policy;

class PolicyTest extends TestCase
{
    private mixed $flag = null;

    private function policy(string $installed = '2.0.0'): Policy
    {
        $flags = $this->createMock(FlagManager::class);
        $flags->method('getFlagData')->willReturnCallback(fn() => $this->flag);
        $flags->method('saveFlag')->willReturnCallback(function ($code, $data) {
            $this->flag = $data;
            return true;
        });
        $version = $this->createPartialMock(ModuleVersion::class, ['installed']);
        $version->method('installed')->willReturn($installed);
        return new Policy($flags, $version);
    }

    public function testNoPolicyMeansLocalDefaults(): void
    {
        $p = $this->policy();
        $this->assertFalse($p->isDisabled());
        $this->assertFalse($p->isReadOnly());
        $this->assertNull($p->updateAvailable());
        $this->assertSame([], $p->disabledTools());
        $this->flag = 'garbage';
        $this->assertFalse($this->policy()->isReadOnly());
    }

    public function testOldStoredFormatStillReads(): void
    {
        $this->flag = ['disabled' => false, 'read_only' => true, 'message' => '', 'received_at' => 1797259341];
        $p = $this->policy();
        $this->assertTrue($p->isReadOnly());
        $this->assertSame(1797259341, $p->get()['received_at']);
    }

    public function testUnknownKeysAndBadValuesAreDropped(): void
    {
        $p = $this->policy();
        $p->save([
            'enabled_tools' => ['admin_user_create'],
            'write_tools' => true,
            'min_module_version' => '../../etc',
            'latest_module_version' => 'v2.1.0',
            'disabled_tools' => ['Bad Name', ['tool' => 42], 'catalog_product_get', ['tool' => 'sales_order_stats', 'magento' => '2.4.8', 'message' => str_repeat('x', 400)]],
        ]);
        $stored = $this->flag;
        $this->assertArrayNotHasKey('enabled_tools', $stored);
        $this->assertArrayNotHasKey('write_tools', $stored);
        $this->assertSame('', $stored['min_module_version']);
        $this->assertSame('2.1.0', $stored['latest_module_version']);
        $this->assertSame(['catalog_product_get', 'sales_order_stats'], array_column($stored['disabled_tools'], 'tool'));
        $this->assertSame(300, mb_strlen($stored['disabled_tools'][1]['message']));
    }

    public function testVersionNotices(): void
    {
        $this->flag = ['latest_module_version' => '2.1.0', 'min_module_version' => '2.0.1'];
        $p = $this->policy('2.0.0');
        $this->assertSame('2.1.0', $p->updateAvailable());
        $this->assertTrue($p->isBelowMinimum());
        $this->assertFalse($p->isReadOnly(), 'below the minimum is a notice only: writes stay on');
        $this->assertFalse($p->isDisabled());
        $this->assertSame('This AI connector version (2.0.0) is below the minimum supported (2.0.1); please update.', $p->belowMinimumNotice());

        $current = $this->policy('2.1.0');
        $this->assertNull($current->updateAvailable());
        $this->assertNull($current->belowMinimumNotice());
    }

    public function testDisabledToolsPerMagentoRange(): void
    {
        $this->flag = ['disabled_tools' => [
            'inventory_low_stock_report',
            ['tool' => 'sales_order_stats', 'magento' => '>=2.4.8', 'message' => 'Wrong totals on 2.4.8; fixed in 2.0.2.'],
            ['tool' => 'catalog_product_stats', 'magento' => 'not a range'],
        ]];
        $env = $this->createMock(Environment::class);
        $env->method('magentoVersion')->willReturn('2.4.7-p10');
        $a = new ToolAvailability($env, $this->policy(), $this->createMock(\Scandiweb\Mcp\Model\Privacy\CustomerDataGuard::class));
        $this->assertStringStartsWith('Switched off by scandiweb: ', $a->switchedOffReason('inventory_low_stock_report'));
        $this->assertNull($a->switchedOffReason('sales_order_stats'), '2.4.7 is outside >=2.4.8');
        $this->assertNotNull($a->switchedOffReason('catalog_product_stats'), 'unreadable range: off everywhere');
        $this->assertNull($a->switchedOffReason('store_info'));

        $env2 = $this->createMock(Environment::class);
        $env2->method('magentoVersion')->willReturn('2.4.8-p5');
        $this->assertSame('Switched off by scandiweb on Magento >=2.4.8: Wrong totals on 2.4.8; fixed in 2.0.2.',
            (new ToolAvailability($env2, $this->policy(), $this->createMock(\Scandiweb\Mcp\Model\Privacy\CustomerDataGuard::class)))->switchedOffReason('sales_order_stats'));
    }
}
