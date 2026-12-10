<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Service;

/**
 * PKCE (RFC 7636), S256 only. Every client of this server is public (no client
 * secret), so PKCE is the only proof that the party redeeming a code is the one
 * that started the flow. It is therefore mandatory, never optional.
 */
class Pkce
{
    public const METHOD_S256 = 'S256';

    /**
     * Check the PKCE parameters of an authorization request.
     *
     * @return string|null error description, or null when acceptable
     */
    public function validateRequest(string $challenge, string $method): ?string
    {
        if ($challenge === '') {
            return 'code_challenge is required (PKCE).';
        }
        if ($method !== self::METHOD_S256) {
            return 'code_challenge_method must be S256.';
        }
        if (!$this->isValidChallenge($challenge)) {
            return 'code_challenge is not a valid S256 challenge.';
        }

        return null;
    }

    /** An S256 challenge is the base64url of a SHA-256 digest: exactly 43 characters. */
    public function isValidChallenge(string $challenge): bool
    {
        return (bool)preg_match('/\A[A-Za-z0-9_-]{43}\z/', $challenge);
    }

    public function isValidVerifier(string $verifier): bool
    {
        return (bool)preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $verifier);
    }

    /**
     * True only when a challenge was stored and the verifier hashes to it.
     */
    public function verify(string $challenge, string $method, string $verifier): bool
    {
        if ($method !== self::METHOD_S256 || !$this->isValidChallenge($challenge) || !$this->isValidVerifier($verifier)) {
            return false;
        }

        return hash_equals($challenge, $this->challengeFor($verifier));
    }

    public function challengeFor(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }
}
