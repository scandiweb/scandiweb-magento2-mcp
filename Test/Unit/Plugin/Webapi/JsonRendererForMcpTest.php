<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Plugin\Webapi;

use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\Framework\Webapi\Rest\Request;
use Magento\Framework\Webapi\Rest\Response\Renderer\Json;
use Magento\Framework\Webapi\Rest\Response\RendererFactory;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Plugin\Webapi\JsonRendererForMcp;

class JsonRendererForMcpTest extends TestCase
{
    private function plugin(string $path, Json $json): JsonRendererForMcp
    {
        $request = $this->createMock(Request::class);
        $request->method('getPathInfo')->willReturn($path);
        $om = $this->createMock(ObjectManagerInterface::class);
        $om->method('get')->with(Json::class)->willReturn($json);
        return new JsonRendererForMcp($request, $om);
    }

    public function testFallsBackToJsonOnMcpPath(): void
    {
        $json = $this->createMock(Json::class);
        $result = $this->plugin('/rest/V1/mcp', $json)->aroundGet(
            $this->createMock(RendererFactory::class),
            fn() => throw new WebapiException(__('cannot match Accept'))
        );
        $this->assertSame($json, $result);
    }

    public function testOtherPathsKeepMagentoBehaviour(): void
    {
        $this->expectException(WebapiException::class);
        $this->plugin('/rest/V1/products', $this->createMock(Json::class))->aroundGet(
            $this->createMock(RendererFactory::class),
            fn() => throw new WebapiException(__('cannot match Accept'))
        );
    }
}
