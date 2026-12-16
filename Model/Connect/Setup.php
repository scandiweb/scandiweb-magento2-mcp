<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Connect;

use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\OAuth\ClientBook;

/**
 * Creates the ready-made clients the Connect AI page relies on, so an admin never has to type redirect URIs.
 */
class Setup
{
    public function __construct(private readonly ClientBook $clients, private readonly Config $config)
    {
    }

    /**
     * @return string[] ids created now
     */
    public function ensurePresets(?int $adminId): array
    {
        $created = [];
        $scopes = $this->config->isWritingAllowed() ? ['mcp:read', 'mcp:write'] : ['mcp:read'];
        foreach (Presets::ALL as $id => $preset) {
            if ($this->clients->get($id) === null) {
                $this->clients->create($preset['name'], $preset['redirect_uris'], $scopes, $adminId, $id);
                $created[] = $id;
            }
        }
        return $created;
    }
}
