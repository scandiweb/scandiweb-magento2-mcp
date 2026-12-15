<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Audit;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Audit\SensitiveDataScrubber;

class SensitiveDataScrubberTest extends TestCase
{
    public function testMasksSensitiveKeysAndEmailsAnywhere(): void
    {
        $out = (new SensitiveDataScrubber())->scrub([
            'sku' => 'ABC-1',
            'filter' => ['email' => 'john@example.com', 'telephone' => '+371 2000000', 'note' => 'mail me at jane.doe@shop.lv'],
            'customer' => ['firstname' => 'John', 'lastname' => 'Smith', 'street' => ['Brivibas 1']],
            'password' => 'secret',
        ]);
        $json = json_encode($out);

        $this->assertSame('ABC-1', $out['sku']);
        foreach (['john@example.com', '2000000', 'jane.doe@shop.lv', 'John', 'Smith', 'Brivibas', 'secret'] as $leak) {
            $this->assertStringNotContainsString($leak, $json);
        }
    }
}
