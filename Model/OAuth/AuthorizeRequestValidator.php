<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\OAuth;

class AuthorizeRequestValidator
{
    public function __construct(
        private readonly ClientBook $clients,
        private readonly RedirectMatcher $redirectMatcher,
        private readonly Pkce $pkce,
        private readonly Urls $urls
    ) {
    }

    /**
     * @param array<string, mixed> $params
     * @return array{client_id: string, client_name: string, redirect_uri: string, scope: string, state: string, code_challenge: string}
     * @throws OAuthRejection
     */
    public function validate(array $params): array
    {
        $clientId = $this->str($params, 'client_id');
        $client = $this->clients->get($clientId);
        if ($client === null || $client['revoked'] === 1) {
            throw new OAuthRejection('invalid_client', 'Unknown or revoked client.');
        }
        $redirectUri = $this->str($params, 'redirect_uri');
        if (!$this->redirectMatcher->matches($redirectUri, $client['redirect_uris'])) {
            throw new OAuthRejection('invalid_request', 'redirect_uri is not registered for this client.');
        }
        // From here the redirect target is trusted, so errors go back to the client.
        if ($this->str($params, 'response_type') !== 'code') {
            throw new OAuthRejection('unsupported_response_type', 'Only response_type=code is supported.', true);
        }
        $challenge = $this->str($params, 'code_challenge');
        if (!$this->pkce->isValidChallenge($challenge)) {
            throw new OAuthRejection('invalid_request', 'A valid PKCE code_challenge is required.', true);
        }
        if ($this->str($params, 'code_challenge_method') !== 'S256') {
            throw new OAuthRejection('invalid_request', 'code_challenge_method must be S256.', true);
        }
        $resource = $this->str($params, 'resource');
        if ($resource !== '' && rtrim($resource, '/') !== $this->urls->getResource()) {
            throw new OAuthRejection('invalid_target', 'This server only issues tokens for its own MCP endpoint.', true);
        }
        $state = $this->str($params, 'state');
        if (strlen($state) > 1024) {
            throw new OAuthRejection('invalid_request', 'state is too long.', true);
        }

        $requested = array_filter(explode(' ', $this->str($params, 'scope')));
        $granted = array_values(array_intersect($requested ?: ['mcp:read'], $client['allowed_scopes']));
        if (!$granted) {
            $granted = in_array('mcp:read', $client['allowed_scopes'], true) ? ['mcp:read'] : [];
        }
        if (!$granted) {
            throw new OAuthRejection('invalid_scope', 'None of the requested scopes is allowed for this client.', true);
        }

        return [
            'client_id' => $this->clients->normaliseId($clientId),
            'client_name' => $client['name'],
            'redirect_uri' => $redirectUri,
            'scope' => implode(' ', $granted),
            'state' => $state,
            'code_challenge' => $challenge,
        ];
    }

    private function str(array $params, string $key): string
    {
        $value = $params[$key] ?? '';
        return is_string($value) ? trim($value) : '';
    }
}
