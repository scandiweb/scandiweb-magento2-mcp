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
use Scandiweb\Mcp\Model\Connect\Presets;
use Scandiweb\Mcp\Model\OAuth\RedirectMatcher;

class PresetsTest extends TestCase
{
    public function testClaudeCodeCommandIsReadyToPaste(): void
    {
        self::assertSame(
            'claude mcp add --transport http --client-id claude-code --callback-port 33418 -s user magento-shop-example-com https://shop.example.com/rest/V1/mcp',
            Presets::claudeCodeCommand('https://shop.example.com/rest/V1/mcp', 'shop.example.com')
        );
    }

    public function testClaudeInstallLinkMatchesTheDocumentedFormat(): void
    {
        self::assertSame(
            'https://claude.ai/customize/connectors?modal=add-custom-connector&connectorName=Magento%20shop.example.com&connectorUrl=https%3A%2F%2Fshop.example.com%2Frest%2FV1%2Fmcp',
            Presets::claudeInstallUrl('https://shop.example.com/rest/V1/mcp', 'Magento shop.example.com')
        );
        self::assertStringStartsWith('https://claude.ai/admin-settings/connectors?modal=add-custom-connector&', Presets::claudeInstallUrl('https://s.example/rest/V1/mcp', 'x', true));
    }

    public function testVscodeInstallLinkCarriesAnHttpServer(): void
    {
        $url = Presets::vscodeInstallUrl('https://shop.example.com/rest/V1/mcp', 'shop.example.com');
        self::assertStringStartsWith('vscode:mcp/install?', $url);
        self::assertSame(
            ['name' => 'magento-shop-example-com', 'type' => 'http', 'url' => 'https://shop.example.com/rest/V1/mcp'],
            json_decode(rawurldecode(substr($url, strlen('vscode:mcp/install?'))), true)
        );
    }

    public function testEveryPresetRedirectPassesRegistrationRules(): void
    {
        $matcher = new RedirectMatcher();
        foreach (Presets::ALL as $id => $preset) {
            foreach ($preset['redirect_uris'] as $uri) {
                self::assertNull($matcher->validateForRegistration($uri), "$id: $uri");
            }
        }
        self::assertNull(Presets::get('anything-else'));
    }
}
