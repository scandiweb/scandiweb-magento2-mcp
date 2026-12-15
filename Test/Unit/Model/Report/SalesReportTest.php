<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Report;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Clock;
use Scandiweb\Mcp\Model\Report\SalesReport;

if (!class_exists(\IntlDateFormatter::class)) {
    // TimezoneInterface names IntlDateFormatter constants in its signatures; the intl extension is not needed here.
    class_alias(IntlDateFormatterConstants::class, 'IntlDateFormatter');
}

final class IntlDateFormatterConstants
{
    public const FULL = 0;
    public const LONG = 1;
    public const MEDIUM = 2;
    public const SHORT = 3;
    public const NONE = -1;
}

class SalesReportTest extends TestCase
{
    private function report(): SalesReport
    {
        $timezone = $this->createMock(TimezoneInterface::class);
        $timezone->method('getConfigTimezone')->willReturnCallback(fn($type = null, $code = null) => match ($code) {
            'us' => 'America/New_York',
            'de' => 'Europe/Berlin',
            default => 'Europe/London',
        });
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->willReturnCallback(function ($id) {
            $store = $this->createMock(StoreInterface::class);
            $store->method('getCode')->willReturn([1 => 'default', 2 => 'us', 3 => 'de'][$id]);
            return $store;
        });
        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturn(strtotime('2026-12-15 12:00:00 UTC'));
        return new SalesReport(
            $this->createMock(ResourceConnection::class),
            $timezone,
            $stores,
            $clock,
            $this->createMock(ProductResource::class),
            $this->createMock(CategoryRepositoryInterface::class),
            $this->createMock(CategoryCollectionFactory::class),
            $this->createMock(AdminScope::class)
        );
    }

    public function testDaysFollowTheFilteredStoresTimezone(): void
    {
        $report = $this->report();
        $all = $report->period(['preset' => 'today']);
        $this->assertSame('Europe/London', $all['timezone']);
        $this->assertSame('2026-12-15 00:00:00', $all['from_utc']);

        $us = $report->period(['from' => '2026-12-01', 'to' => '2026-12-01'], 'last_30_days', [2]);
        $this->assertSame('America/New_York', $us['timezone']);
        $this->assertSame('2026-12-01 05:00:00', $us['from_utc']);
        $this->assertSame('2026-12-02 05:00:00', $us['to_utc_exclusive']);
        $this->assertArrayNotHasKey('timezone_note', $us);

        $mixed = $report->period(['preset' => 'today'], 'last_30_days', [2, 3]);
        $this->assertSame('Europe/London', $mixed['timezone']);
        $this->assertStringContainsString('different timezones (America/New_York, Europe/Berlin)', $mixed['timezone_note']);
    }
}
