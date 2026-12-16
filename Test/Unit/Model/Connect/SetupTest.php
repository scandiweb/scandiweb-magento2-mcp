<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Connect;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Connect\Presets;
use Scandiweb\Mcp\Model\Connect\Setup;
use Scandiweb\Mcp\Model\OAuth\ClientBook;

class SetupTest extends TestCase
{
    public function testCreatesOnlyMissingPresetsWithScopesFromSettings(): void
    {
        $existing = ['claude' => ['client_id' => 'claude']];
        $created = [];
        $clients = $this->createMock(ClientBook::class);
        $clients->method('get')->willReturnCallback(fn($id) => $existing[$id] ?? null);
        $clients->method('create')->willReturnCallback(function ($name, $uris, $scopes, $by, $id) use (&$created) {
            $created[$id] = [$uris, $scopes, $by];
            return $id;
        });
        $config = $this->createMock(Config::class);
        $config->method('isWritingAllowed')->willReturn(false);

        self::assertSame(['claude-code'], (new Setup($clients, $config))->ensurePresets(7));
        self::assertSame([Presets::ALL['claude-code']['redirect_uris'], ['mcp:read'], 7], $created['claude-code']);
    }
}
