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
use Magento\Framework\Module\Manager;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Api\Data\Requirement;
use Scandiweb\Mcp\Model\Compat\Environment;
use Scandiweb\Mcp\Model\Inventory\Msi;

class EnvironmentTest extends TestCase
{
    private function env(string $version, string $edition = 'Community', array $modules = [], bool $msi = false, bool $msiPartial = false): Environment
    {
        $meta = $this->createMock(ProductMetadataInterface::class);
        $meta->method('getVersion')->willReturn($version);
        $meta->method('getEdition')->willReturn($edition);
        $mm = $this->createMock(Manager::class);
        $mm->method('isEnabled')->willReturnCallback(fn($m) => in_array($m, $modules, true));
        $msiModel = $this->createMock(Msi::class);
        $msiModel->method('isEnabled')->willReturn($msi);
        $msiModel->method('isPartial')->willReturn($msiPartial);
        return new Environment($meta, $mm, $msiModel);
    }

    public function testTestedRange(): void
    {
        foreach (['2.4.4-p13', '2.4.5-p14', '2.4.6-p15', '2.4.7-p10', '2.4.8-p5', '2.4.9'] as $v) {
            $this->assertTrue($this->env($v)->isTestedVersion(), $v);
            $this->assertNull($this->env($v)->untestedNotice());
        }
        foreach (['2.4.3-p3', '2.4.10', '2.5.0'] as $v) {
            $this->assertFalse($this->env($v)->isTestedVersion(), $v);
            $this->assertStringContainsString("Magento $v is outside the versions this AI connector is tested on (2.4.4 – 2.4.9)", $this->env($v)->untestedNotice());
        }
        $this->assertStringContainsString('could not be read', $this->env('UNKNOWN')->untestedNotice());
    }

    public function testVersionRequirement(): void
    {
        $this->assertNull($this->env('2.4.8-p5')->unmetReason([Requirement::magento('>=2.4.8')]));
        $this->assertSame(
            'Not supported in this store: needs Magento 2.4.8 or newer (this store runs Adobe Commerce B2B 2.4.7-p10).',
            $this->env('2.4.7-p10', 'B2B')->unmetReason([Requirement::magento('>=2.4.8')])
        );
        $this->assertNotNull($this->env('UNKNOWN')->unmetReason([Requirement::magento('>=2.4.6')]), 'unreadable version never satisfies');
    }

    public function testEditionRequirement(): void
    {
        $this->assertSame('Not supported in this store: needs Adobe Commerce.', $this->env('2.4.8', 'Community')->unmetReason([Requirement::edition('Commerce')]));
        $this->assertNull($this->env('2.4.8', 'Enterprise')->unmetReason([Requirement::edition('Commerce')]));
        $this->assertNull($this->env('2.4.8', 'B2B')->unmetReason([Requirement::edition('Commerce')]));
        $this->assertSame('Not supported in this store: needs Adobe Commerce B2B.', $this->env('2.4.8', 'Enterprise')->unmetReason([Requirement::edition('B2B')]));
        $this->expectException(\InvalidArgumentException::class);
        Requirement::edition('Gold');
    }

    public function testModuleAndFeatureRequirements(): void
    {
        $env = $this->env('2.4.7', 'Community', ['Magento_SalesRule']);
        $this->assertSame(
            'Not supported in this store: needs Magento Inventory (MSI) and Company accounts (Magento_Company).',
            $env->unmetReason([Requirement::feature(Environment::MSI), Requirement::module('Magento_Company', 'Company accounts')])
        );
        // Module enabled but its code missing (class check) still counts as absent.
        $this->assertSame(interface_exists('Magento\SalesRule\Api\RuleRepositoryInterface'), $env->has(Environment::CART_RULES));
        $this->assertFalse($env->has('no_such_feature'));
        $this->assertNull($env->unmetReason([]));
    }

    public function testFeatureMapReportsMsiState(): void
    {
        $this->assertSame('partial', $this->env('2.4.7', 'Community', [], false, true)->features()[Environment::MSI]);
        $this->assertSame('full', $this->env('2.4.7', 'Community', [], true)->features()[Environment::MSI]);
        $f = $this->env('2.4.7', 'B2B', ['Magento_AdminGws', 'Magento_Staging', 'Magento_Company'])->features();
        $this->assertTrue($f[Environment::ROLE_SCOPES]);
        $this->assertTrue($f[Environment::STAGING]);
        $this->assertTrue($f[Environment::B2B]);
        $this->assertFalse($f[Environment::HYVA_CMS]);
    }
}
