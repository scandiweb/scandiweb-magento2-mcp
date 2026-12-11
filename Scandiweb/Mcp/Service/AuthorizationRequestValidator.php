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
 * Validates an OAuth authorization request. Used twice with the same rules: when
 * the consent screen is rendered and again when the admin's decision is posted,
 * so a tampered form cannot approve something the screen never showed.
 */
class AuthorizationRequestValidator
{
    /** Request parameters carried from the consent screen to the decision post. */
    public const PARAMS = [
        'client_id', 'redirect_uri', 'response_type', 'state', 'scope',
        'code_challenge', 'code_challenge_method', 'resource',
    ];

    private const MAX_LENGTHS = ['state' => 1024, 'scope' => 1000, 'resource' => 512];

    public function __construct(
        private OAuthStorage $storage,
        private RedirectUriValidator $redirectUriValidator,
        private Pkce $pkce
    ) {
    }

    /**
     * @param array<string,mixed> $params raw request parameters
     * @return array{error:?string,client:?array<string,mixed>,params:array<string,string>}
     *         `error` is null when the request is valid; `params` holds the known
     *         parameters as strings either way.
     */
    public function validate(array $params): array
    {
        $clean = [];
        foreach (self::PARAMS as $key) {
            $clean[$key] = isset($params[$key]) && is_scalar($params[$key]) ? (string)$params[$key] : '';
        }

        $client = $this->storage->getClient($clean['client_id']);
        if ($client === null) {
            return $this->result('Invalid client_id.', null, $clean);
        }
        // Exact match against what the client registered, and still acceptable under
        // the current allowlist (an admin may have removed the host since).
        if ($clean['redirect_uri'] === ''
            || !in_array($clean['redirect_uri'], $client['redirect_uris'], true)
            || !$this->redirectUriValidator->isAllowed($clean['redirect_uri'])
        ) {
            return $this->result('redirect_uri is not registered for this client or is no longer allowed.', null, $clean);
        }
        if ($clean['response_type'] !== 'code') {
            return $this->result('Unsupported response_type (expected "code").', $client, $clean);
        }
        $pkceError = $this->pkce->validateRequest($clean['code_challenge'], $clean['code_challenge_method']);
        if ($pkceError !== null) {
            return $this->result($pkceError, $client, $clean);
        }
        foreach (self::MAX_LENGTHS as $key => $max) {
            if (strlen($clean[$key]) > $max) {
                return $this->result(sprintf('%s is too long.', $key), $client, $clean);
            }
        }

        return $this->result(null, $client, $clean);
    }

    /**
     * @param array<string,mixed>|null $client
     * @param array<string,string> $params
     * @return array{error:?string,client:?array<string,mixed>,params:array<string,string>}
     */
    private function result(?string $error, ?array $client, array $params): array
    {
        return ['error' => $error, 'client' => $client, 'params' => $params];
    }
}
