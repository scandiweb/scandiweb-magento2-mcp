<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Router;

use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\Request\Http;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Controller\Oauth\AuthorizationServerMetadata;
use Scandiweb\Mcp\Controller\Oauth\ProtectedResourceMetadata;
use Scandiweb\Mcp\Router\WellKnownRouter;

/**
 * The discovery paths are always routed to the module's controllers, which answer
 * 404 themselves while OAuth is off, so Magento's cacheable 404 page is never
 * served (and cached) for them.
 */
class WellKnownRouterTest extends TestCase
{
    private ?string $created = null;

    private function match(string $path): ?ActionInterface
    {
        $factory = $this->createMock(ActionFactory::class);
        $factory->method('create')->willReturnCallback(function (string $class) {
            $this->created = $class;

            return $this->createMock(ActionInterface::class);
        });
        $request = $this->createMock(Http::class);
        $request->method('getPathInfo')->willReturn($path);

        return (new WellKnownRouter($factory))->match($request);
    }

    /**
     * @dataProvider routedProvider
     */
    public function testDiscoveryDocumentsAreRouted(string $path, string $controller): void
    {
        $this->assertNotNull($this->match($path));
        $this->assertSame($controller, $this->created);
    }

    public static function routedProvider(): array
    {
        return [
            ['/.well-known/oauth-protected-resource', ProtectedResourceMetadata::class],
            ['/.well-known/oauth-protected-resource/', ProtectedResourceMetadata::class],
            ['/.well-known/oauth-authorization-server', AuthorizationServerMetadata::class],
        ];
    }

    /**
     * @dataProvider ignoredProvider
     */
    public function testEverythingElseIsLeftToMagento(string $path): void
    {
        $this->assertNull($this->match($path));
        $this->assertNull($this->created);
    }

    public static function ignoredProvider(): array
    {
        return [
            ['/.well-known/security.txt'],
            ['/.well-known/oauth-protected-resource/extra'],
            ['/well-known/oauth-protected-resource'],
            ['/customer/account'],
            ['/'],
        ];
    }
}
