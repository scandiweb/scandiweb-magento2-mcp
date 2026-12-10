<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Service\PendingAuthorization;
use Scandiweb\Mcp\Test\Unit\FakeBackendSession;

/**
 * The authorization request kept across an admin login: short-lived, and it can
 * only send the admin back a few times.
 */
class PendingAuthorizationTest extends TestCase
{
    private const KEY = 'scandiweb_mcp_pending_authorization';

    private FakeBackendSession $session;

    private PendingAuthorization $pending;

    protected function setUp(): void
    {
        $this->session = new FakeBackendSession();
        $this->pending = new PendingAuthorization($this->session);
    }

    public function testNothingToResumeByDefault(): void
    {
        $this->assertFalse($this->pending->exists());
        $this->assertNull($this->pending->resume());
    }

    public function testRememberedRequestCanBeResumedUntilForgotten(): void
    {
        $this->pending->remember(['client_id' => 'mcp-abc']);

        $this->assertTrue($this->pending->exists());
        $this->assertSame(['client_id' => 'mcp-abc'], $this->pending->resume());

        $this->pending->forget();
        $this->assertFalse($this->pending->exists());
    }

    public function testExpiresAfterTenMinutes(): void
    {
        $this->pending->remember(['client_id' => 'mcp-abc']);
        $this->assertEqualsWithDelta(time() + 600, $this->session->values[self::KEY]['expires'], 2);

        $this->session->values[self::KEY]['expires'] = time() - 1;

        $this->assertNull($this->pending->resume());
        $this->assertFalse($this->pending->exists(), 'an expired request is dropped');
    }

    public function testCanOnlySendTheAdminBackThreeTimes(): void
    {
        $this->pending->remember(['client_id' => 'mcp-abc']);

        $this->assertNotNull($this->pending->resume());
        $this->assertNotNull($this->pending->resume());
        $this->assertNotNull($this->pending->resume());
        $this->assertNull($this->pending->resume());
        $this->assertFalse($this->pending->exists());
    }

    public function testMalformedSessionDataIsDropped(): void
    {
        $this->session->values[self::KEY] = ['params' => 'nope', 'expires' => time() + 60];

        $this->assertNull($this->pending->resume());
        $this->assertFalse($this->pending->exists());
    }
}
