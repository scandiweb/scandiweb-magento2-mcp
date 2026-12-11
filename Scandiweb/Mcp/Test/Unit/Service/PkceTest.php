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
use Scandiweb\Mcp\Service\Pkce;

class PkceTest extends TestCase
{
    /** RFC 7636, Appendix B. */
    private const VERIFIER  = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    public function testRfcVectorVerifies(): void
    {
        $pkce = new Pkce();

        $this->assertSame(self::CHALLENGE, $pkce->challengeFor(self::VERIFIER));
        $this->assertTrue($pkce->verify(self::CHALLENGE, 'S256', self::VERIFIER));
    }

    public function testAuthorizationRequestMustCarryAnS256Challenge(): void
    {
        $pkce = new Pkce();

        $this->assertNull($pkce->validateRequest(self::CHALLENGE, 'S256'));
        $this->assertNotNull($pkce->validateRequest('', 'S256'), 'missing challenge');
        $this->assertNotNull($pkce->validateRequest(self::CHALLENGE, ''), 'missing method (would default to plain)');
        $this->assertNotNull($pkce->validateRequest(self::CHALLENGE, 'plain'), 'plain method');
        $this->assertNotNull($pkce->validateRequest(self::CHALLENGE, 's256'), 'method is case-sensitive');
        $this->assertNotNull($pkce->validateRequest('too-short', 'S256'), 'malformed challenge');
        $this->assertNotNull($pkce->validateRequest(self::CHALLENGE . '=', 'S256'), 'padded challenge');
        $this->assertNotNull($pkce->validateRequest(substr(self::CHALLENGE, 0, 42) . "\n", 'S256'), 'newline in challenge');
        $this->assertFalse($pkce->isValidVerifier(self::VERIFIER . "\n"), 'trailing newline in verifier');
    }

    /**
     * @dataProvider failingVerificationProvider
     */
    public function testVerificationFails(string $challenge, string $method, string $verifier): void
    {
        $this->assertFalse((new Pkce())->verify($challenge, $method, $verifier));
    }

    public static function failingVerificationProvider(): array
    {
        return [
            'no stored challenge'         => ['', 'S256', self::VERIFIER],
            'no stored challenge, no verifier' => ['', '', ''],
            'no verifier'                 => [self::CHALLENGE, 'S256', ''],
            'wrong verifier'              => [self::CHALLENGE, 'S256', str_repeat('a', 43)],
            'plain method'                => [self::VERIFIER, 'plain', self::VERIFIER],
            'challenge sent as verifier'  => [self::CHALLENGE, 'S256', self::CHALLENGE],
            'verifier too short'          => [self::CHALLENGE, 'S256', 'short'],
            'verifier with illegal chars' => [self::CHALLENGE, 'S256', str_repeat('!', 43)],
        ];
    }
}
