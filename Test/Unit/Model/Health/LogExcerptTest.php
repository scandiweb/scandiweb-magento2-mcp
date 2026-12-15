<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Health;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Health\LogExcerpt;

class LogExcerptTest extends TestCase
{
    private const LOG = "tail of an older line\n"
        . "[2026-12-14T10:00:00.000000+00:00] main.INFO: first [] []\n"
        . "[2026-12-14T11:00:00.000000+00:00] main.CRITICAL: boom password=hunter2 [] []\n"
        . "#0 /var/www/a.php(1): x()\n"
        . "#1 {main}\n"
        . "[2026-12-14T12:00:00.000000+00:00] main.INFO: last [] []\n";

    private static function pick(int $max, ?string $contains = null, ?int $since = null): array
    {
        return LogExcerpt::select(self::LOG, $max, $contains, $since, fn(string $l) => str_replace('hunter2', '[redacted]', $l));
    }

    public function testNewestRecordsInOrder(): void
    {
        $r = self::pick(4);
        $this->assertSame(['[2026-12-14T11:00:00.000000+00:00] main.CRITICAL: boom password=[redacted] [] []', '#0 /var/www/a.php(1): x()', '#1 {main}',
            '[2026-12-14T12:00:00.000000+00:00] main.INFO: last [] []'], $r['lines']);
        $this->assertTrue($r['more_available']);
    }

    public function testFilterKeepsWholeRecordAndMatchesRedactedText(): void
    {
        $r = self::pick(50, 'a.php');
        $this->assertSame(1, $r['records_matched']);
        $this->assertCount(3, $r['lines']);
        $this->assertSame(0, self::pick(50, 'hunter2')['records_matched']);
    }

    public function testSinceDropsOlderAndHeadlessRecords(): void
    {
        $r = self::pick(50, null, strtotime('2026-12-14T10:30:00Z'));
        $this->assertSame(2, $r['records_matched']);
        $this->assertStringContainsString('boom', $r['lines'][0]);
    }

    public function testOversizedRecordKeepsItsHead(): void
    {
        $r = self::pick(2, 'boom');
        $this->assertCount(2, $r['lines']);
        $this->assertTrue($r['more_available']);
    }

    public function testSinceParsing(): void
    {
        $this->assertEqualsWithDelta(time() - 7200, LogExcerpt::parseSince('2h'), 2);
        $this->assertSame(strtotime('2026-12-14T10:00:00Z'), LogExcerpt::parseSince('2026-12-14 10:00'));
        $this->expectExceptionMessage('since must be');
        LogExcerpt::parseSince('yesterday-ish nonsense');
    }
}
