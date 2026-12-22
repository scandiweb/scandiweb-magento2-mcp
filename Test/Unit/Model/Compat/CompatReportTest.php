<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Compat;

use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\FlagManager;
use Magento\Framework\Module\Manager;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Api\ConnectorToolInterface;
use Scandiweb\Mcp\Api\Data\Requirement;
use Scandiweb\Mcp\Api\RequirementsAwareToolInterface;
use Scandiweb\Mcp\Model\Compat\CompatReport;
use Scandiweb\Mcp\Model\Compat\Environment;
use Scandiweb\Mcp\Model\Compat\ModuleVersion;
use Scandiweb\Mcp\Model\Compat\ToolAvailability;
use Scandiweb\Mcp\Model\Inventory\Msi;
use Scandiweb\Mcp\Model\Telemetry\Policy;
use Scandiweb\Mcp\Model\Tool\ToolBox;

class CompatReportTest extends TestCase
{
    private function report(string $magento, array $policy): CompatReport
    {
        $meta = $this->createMock(ProductMetadataInterface::class);
        $meta->method('getVersion')->willReturn($magento);
        $meta->method('getEdition')->willReturn('Community');
        $env = new Environment($meta, $this->createMock(Manager::class), $this->createMock(Msi::class));
        $flags = $this->createMock(FlagManager::class);
        $flags->method('getFlagData')->willReturn($policy);
        $version = $this->createPartialMock(ModuleVersion::class, ['installed']);
        $version->method('installed')->willReturn('2.0.0');
        $p = new Policy($flags, $version);

        $plain = $this->createMock(ConnectorToolInterface::class);
        $plain->method('toolName')->willReturn('store_info');
        $needs = $this->createMock(RequirementsAwareToolInterface::class);
        $needs->method('toolName')->willReturn('b2b_company_search');
        $needs->method('requirements')->willReturn([Requirement::edition(Requirement::B2B)]);
        $stats = $this->createMock(ConnectorToolInterface::class);
        $stats->method('toolName')->willReturn('sales_order_stats');
        return new CompatReport($env, $version, $p, new ToolAvailability($env, $p, $this->createMock(\Scandiweb\Mcp\Model\Privacy\CustomerDataGuard::class)), new ToolBox([$plain, $needs, $stats]));
    }

    public function testCurrentTestedStoreHasNoNotices(): void
    {
        $s = $this->report('2.4.7-p10', [])->summary();
        $this->assertTrue($s['tested']);
        $this->assertArrayNotHasKey('notices', $s);
        $this->assertSame(['b2b_company_search' => 'Not supported in this store: needs Adobe Commerce B2B.'], (array)$s['tools_not_available']);
    }

    public function testNoticesAndKillSwitchAppear(): void
    {
        $r = $this->report('2.4.10', ['latest_module_version' => '2.1.0', 'disabled_tools' => [['tool' => 'sales_order_stats', 'magento' => '>=2.4.10', 'message' => 'Known issue.']]]);
        $s = $r->summary();
        $this->assertFalse($s['tested']);
        $this->assertSame('2.1.0', $s['update_available']);
        $this->assertSame('AI connector update available: 2.1.0 (installed 2.0.0).', $s['notices'][0]);
        $this->assertStringContainsString('Magento 2.4.10 is outside the versions', $s['notices'][1]);
        $this->assertSame('Switched off by scandiweb on Magento >=2.4.10: Known issue.', ((array)$s['tools_not_available'])['sales_order_stats']);
        $this->assertFalse($r->isSerious());
    }

    public function testBelowMinimumIsANoticeOnly(): void
    {
        $r = $this->report('2.4.7-p10', ['min_module_version' => '2.0.1']);
        $this->assertSame(['This AI connector version (2.0.0) is below the minimum supported (2.0.1); please update.'], $r->notices());
        $this->assertTrue($r->isSerious(), 'shown as a major admin message');
    }
}
