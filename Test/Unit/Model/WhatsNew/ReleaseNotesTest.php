<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);
namespace Scandiweb\Mcp\Test\Unit\Model\WhatsNew;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Compat\ModuleVersion;
use Scandiweb\Mcp\Model\WhatsNew\ReleaseNotes;

class ReleaseNotesTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../..';

    private function allTools(): array
    {
        preg_match_all('/<item name="([a-z_]+)" xsi:type="object">Scandiweb\\\\Mcp\\\\Tool\\\\/', (string)file_get_contents(self::ROOT . '/etc/di.xml'), $m);
        return $m[1];
    }

    public function testEveryNamedToolExists(): void
    {
        $notes = new \ReflectionClass(ReleaseNotes::class);
        $tools = array_keys($notes->getConstant('CHECKS'));
        foreach ($notes->getConstant('RELEASES') as $items) {
            foreach ($items as $item) {
                $tools = array_merge($tools, $item['tools']);
            }
        }
        $this->assertSame([], array_values(array_diff($tools, $this->allTools())));
    }

    public function testNotesAreNotAheadOfTheRelease(): void
    {
        $newest = (new ReleaseNotes())->since(null, $this->allTools())[0]['version'];
        $this->assertTrue(version_compare($newest, ModuleVersion::RELEASE, '<='), $newest);
    }

    public function testOnlyWhatTheRoleCanUse(): void
    {
        $notes = new ReleaseNotes();
        $list = $notes->since('2.4.3', ['report_dead_stock']);
        $this->assertSame(['2.4.8', '2.4.4'], array_column($list, 'version'));
        $this->assertSame(['Customer data stays in the store', 'Products that do not sell'], array_column($list[1]['items'], 'title'));
        $this->assertArrayNotHasKey('tools', $list[1]['items'][1]);
        $this->assertSame([['tool' => 'report_dead_stock', 'finds' => 'products in stock that do not sell']], $notes->checks(['report_dead_stock']));
    }

    public function testSinceVersion(): void
    {
        $notes = new ReleaseNotes();
        $this->assertCount(3, $notes->since(null, $this->allTools()));
        $this->assertSame([], $notes->since(ModuleVersion::RELEASE, $this->allTools()));
        $this->assertSame('2.4.3', array_column($notes->since('2.4.0', $this->allTools()), 'version')[5]);
    }
}
