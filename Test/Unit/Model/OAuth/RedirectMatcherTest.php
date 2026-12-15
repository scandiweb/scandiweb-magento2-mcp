<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\OAuth;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\OAuth\RedirectMatcher;

class RedirectMatcherTest extends TestCase
{
    private const ALLOWED = ['https://claude.ai/api/mcp/auth_callback'];

    public function testExactMatchOnly(): void
    {
        $m = new RedirectMatcher();
        $this->assertTrue($m->matches('https://claude.ai/api/mcp/auth_callback', self::ALLOWED));
        $this->assertFalse($m->matches('https://claude.ai/api/mcp/auth_callback/x', self::ALLOWED));
        $this->assertFalse($m->matches('https://claude.ai/api/mcp/auth_callback?x=1', self::ALLOWED));
        $this->assertFalse($m->matches('https://claude.ai.evil.com/api/mcp/auth_callback', self::ALLOWED));
        $this->assertFalse($m->matches('HTTPS://claude.ai/api/mcp/auth_callback', self::ALLOWED));
        $this->assertFalse($m->matches('', self::ALLOWED));
    }

    public function testRegistrationRules(): void
    {
        $m = new RedirectMatcher();
        $this->assertNull($m->validateForRegistration('https://claude.ai/api/mcp/auth_callback'));
        $this->assertNull($m->validateForRegistration('http://127.0.0.1:33418/callback'));
        $this->assertNull($m->validateForRegistration('http://localhost:6274/oauth/callback'));
        $this->assertNotNull($m->validateForRegistration('http://claude.ai/callback'), 'plain http only for loopback');
        $this->assertNotNull($m->validateForRegistration('http://localhost.evil.com/cb'));
        $this->assertNotNull($m->validateForRegistration('https://x.test/cb#frag'));
        $this->assertNotNull($m->validateForRegistration('javascript:alert(1)'));
    }
}
