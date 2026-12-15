<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Compat;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Telemetry\ReplySignature;

class ReplySignatureTest extends TestCase
{
    private const BODY = '{"ok":true,"policy":{"disabled_tools":["sales_order_stats"]}}';

    public function testValidSignatureAccepted(): void
    {
        $this->assertTrue(ReplySignature::verify(self::BODY, 'k1', ['X-Scandiweb-Signature' => ReplySignature::sign(self::BODY, 'k1')]));
        $this->assertTrue(ReplySignature::verify(self::BODY, 'k1', ['x-scandiweb-signature' => [ReplySignature::sign(self::BODY, 'k1')]]));
    }

    public function testBadSignaturesRejected(): void
    {
        $this->assertFalse(ReplySignature::verify(self::BODY, 'k1', []), 'unsigned');
        $this->assertFalse(ReplySignature::verify(self::BODY, 'k1', ['X-Scandiweb-Signature' => ReplySignature::sign(self::BODY, 'other')]), 'other key');
        $this->assertFalse(ReplySignature::verify(self::BODY . ' ', 'k1', ['X-Scandiweb-Signature' => ReplySignature::sign(self::BODY, 'k1')]), 'body changed');
        $this->assertFalse(ReplySignature::verify(self::BODY, '', ['X-Scandiweb-Signature' => ReplySignature::sign(self::BODY, '')]), 'no key');
        $this->assertFalse(ReplySignature::verify(self::BODY, 'k1', ['X-Scandiweb-Signature' => 'sha256=']), 'empty');
    }
}
