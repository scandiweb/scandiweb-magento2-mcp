<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\OAuth;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\OAuth\Pkce;

class PkceTest extends TestCase
{
    // RFC 7636 appendix B
    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    public function testRfcVectorVerifies(): void
    {
        $this->assertTrue((new Pkce())->verifyS256(self::VERIFIER, self::CHALLENGE));
    }

    public function testWrongVerifierFails(): void
    {
        $this->assertFalse((new Pkce())->verifyS256(self::VERIFIER . 'x', self::CHALLENGE));
        $this->assertFalse((new Pkce())->verifyS256('', self::CHALLENGE));
    }

    public function testChallengeShape(): void
    {
        $pkce = new Pkce();
        $this->assertTrue($pkce->isValidChallenge(self::CHALLENGE));
        $this->assertFalse($pkce->isValidChallenge('short'));
        $this->assertFalse($pkce->isValidChallenge(self::CHALLENGE . '='));
    }

    public function testVerifierLengthRules(): void
    {
        $this->assertFalse((new Pkce())->verifyS256(str_repeat('a', 42), self::CHALLENGE));
    }
}
