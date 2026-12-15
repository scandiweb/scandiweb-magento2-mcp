<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Plugin\Webapi;

use Magento\Framework\Webapi\Rest\Request;
use Magento\Framework\Webapi\Rest\RequestValidatorInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Plugin\Webapi\CorsPreflightForMcp;

class CorsPreflightForMcpTest extends TestCase
{
    private function validates(string $method, string $path): bool
    {
        $request = $this->createMock(Request::class);
        $request->method('getMethod')->willReturn($method);
        $request->method('getPathInfo')->willReturn($path);
        $called = false;
        (new CorsPreflightForMcp())->aroundValidate(
            $this->createMock(RequestValidatorInterface::class),
            function () use (&$called) {
                $called = true;
            },
            $request
        );
        return $called;
    }

    public function testOnlyThePreflightToTheConnectorSkipsMagentosMethodCheck(): void
    {
        $this->assertFalse($this->validates('OPTIONS', '/V1/mcp'));
        $this->assertTrue($this->validates('OPTIONS', '/V1/products'));
        $this->assertTrue($this->validates('OPTIONS', '/V1/products/SKU/links/V1/mcp'));
        $this->assertTrue($this->validates('POST', '/V1/mcp'));
    }
}
