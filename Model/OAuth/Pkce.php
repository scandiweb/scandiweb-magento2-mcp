<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\OAuth;

class Pkce
{
    public function isValidChallenge(string $challenge): bool
    {
        return (bool)preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge);
    }

    public function verifyS256(string $verifier, string $challenge): bool
    {
        if (!preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier)) {
            return false;
        }
        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        return hash_equals($challenge, $computed);
    }
}
