<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
/**
 * Dev bridge: lets a stdio-only MCP host (Claude Desktop config file) talk to the store's HTTP endpoint.
 * Reads one JSON-RPC message per line from stdin, POSTs it with the stored token, prints the reply.
 * On 401 it refreshes once through the OAuth token endpoint and saves the rotated tokens.
 *
 * Env: MCP_URL (…/rest/V1/mcp), MCP_TOKEN_ENDPOINT, MCP_CLIENT_ID, MCP_STATE (JSON file with access_token, refresh_token)
 */
declare(strict_types=1);

$url = (string)getenv('MCP_URL');
if ($url === '') {
    fwrite(STDERR, "MCP_URL is not set\n");
    exit(1);
}
$tokenEndpoint = (string)getenv('MCP_TOKEN_ENDPOINT');
$clientId = (string)getenv('MCP_CLIENT_ID');
$stateFile = (string)getenv('MCP_STATE');

function loadState(string $file): array
{
    $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    return is_array($data) ? $data : [];
}

function post(string $url, string $body, array $headers, bool $follow = false): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_POSTREDIR => CURL_REDIR_POST_ALL,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 120,
    ]);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    return [$status, $response === false ? '' : (string)$response, $error];
}

function refresh(string $endpoint, string $clientId, string $stateFile, array $state): ?array
{
    if ($endpoint === '' || empty($state['refresh_token'])) {
        return null;
    }
    [$status, $body] = post($endpoint, http_build_query([
        'grant_type' => 'refresh_token',
        'client_id' => $clientId,
        'refresh_token' => $state['refresh_token'],
    ]), ['Content-Type: application/x-www-form-urlencoded'], true);
    $data = json_decode($body, true);
    if ($status !== 200 || empty($data['access_token'])) {
        fwrite(STDERR, "token refresh failed ($status)\n");
        return null;
    }
    file_put_contents($stateFile, json_encode($data), LOCK_EX);
    chmod($stateFile, 0600);
    return $data;
}

$state = loadState($stateFile);

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') {
        continue;
    }
    $message = json_decode($line, true);
    $id = is_array($message) ? ($message['id'] ?? null) : null;

    for ($attempt = 0; $attempt < 2; $attempt++) {
        [$status, $body, $error] = post($url, $line, [
            'Content-Type: application/json',
            'Accept: application/json, text/event-stream',
            'Authorization: Bearer ' . ($state['access_token'] ?? ''),
        ]);
        if ($status === 401 && $attempt === 0 && ($fresh = refresh($tokenEndpoint, $clientId, $stateFile, $state))) {
            $state = $fresh;
            continue;
        }
        break;
    }

    if ($status === 202 || $id === null) {
        continue;
    }
    $reply = json_decode($body, true);
    if (!is_array($reply) || !isset($reply['jsonrpc'])) {
        $reply = ['jsonrpc' => '2.0', 'id' => $id, 'error' => [
            'code' => -32000,
            'message' => sprintf('Store returned HTTP %d%s', $status, $error !== '' ? ' (' . $error . ')' : ''),
        ]];
    }
    fwrite(STDOUT, json_encode($reply, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    fflush(STDOUT);
}
