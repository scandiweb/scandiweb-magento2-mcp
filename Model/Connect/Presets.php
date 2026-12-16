<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Connect;

/**
 * Ready-made OAuth clients for the common AI apps, so an admin connects with one click instead of typing redirect URIs.
 */
class Presets
{
    public const ALL = [
        'claude' => [
            'name' => 'Claude (claude.ai, desktop and mobile)',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'],
        ],
        'claude-code' => [
            'name' => 'Claude Code',
            'redirect_uris' => ['http://localhost:33418/callback', 'http://127.0.0.1:33418/callback'],
        ],
    ];

    public static function get(string $id): ?array
    {
        return self::ALL[$id] ?? null;
    }

    /**
     * Claude's documented install link: opens "Add custom connector" prefilled; the user still confirms.
     * $forOrganisation uses the Owner variant that adds it for the whole Team/Enterprise organisation.
     */
    public static function claudeInstallUrl(string $mcpUrl, string $name, bool $forOrganisation = false): string
    {
        return 'https://claude.ai/' . ($forOrganisation ? 'admin-settings' : 'customize') . '/connectors?'
            . http_build_query(['modal' => 'add-custom-connector', 'connectorName' => $name, 'connectorUrl' => $mcpUrl], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * VS Code (GitHub Copilot) install link: VS Code asks the user to confirm before adding the server.
     */
    public static function vscodeInstallUrl(string $mcpUrl, string $host): string
    {
        return 'vscode:mcp/install?' . rawurlencode((string)json_encode(
            ['name' => self::serverName($host), 'type' => 'http', 'url' => $mcpUrl],
            JSON_UNESCAPED_SLASHES
        ));
    }

    public static function serverName(string $host): string
    {
        $name = 'magento-' . (preg_replace('/[^a-z0-9]+/', '-', strtolower($host)) ?: 'store');
        return trim(substr($name, 0, 40), '-');
    }

    public static function claudeCodeCommand(string $mcpUrl, string $host): string
    {
        $name = self::serverName($host);
        return sprintf(
            'claude mcp add --transport http --client-id claude-code --callback-port 33418 -s user %s %s',
            $name,
            $mcpUrl
        );
    }
}
