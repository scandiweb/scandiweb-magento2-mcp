<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Service;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Api\ToolInterface;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\ToolPool;
use Scandiweb\Mcp\Service\Authenticator;
use Scandiweb\Mcp\Service\McpServer;
use Scandiweb\Mcp\Service\RequestLogger;

class McpServerTest extends TestCase
{
    /** @var ToolInterface&MockObject */
    private $tool;

    /** @var RequestLogger&MockObject */
    private $logger;

    /** @var State&MockObject */
    private $state;

    private McpServer $server;

    protected function setUp(): void
    {
        $this->tool = $this->createMock(ToolInterface::class);

        $pool = $this->createMock(ToolPool::class);
        $pool->method('getTool')->willReturnCallback(fn(string $name) => $name === 'demo_tool' ? $this->tool : null);

        $this->logger = $this->createMock(RequestLogger::class);

        $this->state = $this->createMock(State::class);
        $this->state->method('emulateAreaCode')->willReturnCallback(static fn($area, callable $callback) => $callback());

        $auth = $this->createMock(Authenticator::class);
        $auth->method('canUseTool')->willReturn(true);
        $auth->method('getAdminUserId')->willReturn(7);
        $auth->method('getClientId')->willReturn('mcp-abc');
        $auth->method('getAuthMethod')->willReturn(Authenticator::METHOD_OAUTH);

        $this->server = new McpServer($pool, $this->createMock(Config::class), $this->logger, $this->state);
        $this->server->setAuthenticator($auth);
        $this->server->setClientIp('203.0.113.7');
    }

    /**
     * @param array<string,mixed> $arguments
     * @return array<string,mixed>
     */
    private function call(array $arguments = []): array
    {
        return (array)$this->server->process([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'tools/call',
            'params'  => ['name' => 'demo_tool', 'arguments' => $arguments],
        ]);
    }

    public function testInternalExceptionDetailIsLoggedNotReturned(): void
    {
        $secret = 'SQLSTATE[42S02]: Base table not found: SELECT * FROM admin_user in /var/www/app/code/X.php';
        $this->tool->method('execute')->willThrowException(new \RuntimeException($secret));
        $this->logger->expects($this->once())->method('logException')
            ->with($this->anything(), $this->isInstanceOf(\RuntimeException::class))->willReturn('1a2b3c4d');

        $response = $this->call();

        $this->assertSame(-32603, $response['error']['code']);
        $this->assertStringContainsString('1a2b3c4d', $response['error']['message']);
        $this->assertStringNotContainsString('SQLSTATE', json_encode($response));
        $this->assertStringNotContainsString('/var/www', json_encode($response));
        $this->assertStringNotContainsString('admin_user', json_encode($response));
    }

    /**
     * Libraries throw InvalidArgumentException with internal detail too: only the
     * server's own protocol errors are returned verbatim.
     */
    public function testInvalidArgumentExceptionFromAToolIsNotReturnedEither(): void
    {
        $this->tool->method('execute')
            ->willThrowException(new \InvalidArgumentException('Unable to unserialize value in /data/web/vendor/x.php', 42));
        $this->logger->expects($this->once())->method('logException')->willReturn('9f8e7d6c');

        $response = $this->call();

        $this->assertSame(-32603, $response['error']['code']);
        $this->assertStringNotContainsString('unserialize', json_encode($response));
        $this->assertStringNotContainsString('/data/web', json_encode($response));
    }

    public function testToolCallIsLoggedWithWhoDidIt(): void
    {
        $arguments = ['action' => 'update', 'page_id' => 12];
        $result    = ['success' => true, 'data' => ['page_id' => 12]];
        $this->tool->method('execute')->with($arguments)->willReturn($result);

        $this->logger->expects($this->once())->method('logToolCall')->with(
            'demo_tool',
            false,
            null,
            $arguments,
            $result,
            ['admin_id' => 7, 'client_id' => 'mcp-abc', 'auth' => Authenticator::METHOD_OAUTH, 'ip' => '203.0.113.7']
        );

        $response = $this->call($arguments);

        $this->assertFalse($response['result']['isError']);
    }

    public function testToolRunsWithAdminAreaEmulated(): void
    {
        $this->tool->method('execute')->willReturn(['success' => true, 'data' => []]);
        $this->state->expects($this->once())->method('emulateAreaCode')->with(Area::AREA_ADMINHTML, $this->isType('callable'));

        $this->call();
    }

    public function testUnknownToolAndMethodDoNotEchoInput(): void
    {
        $response = (array)$this->server->process([
            'id' => 1, 'method' => 'tools/call', 'params' => ['name' => '<script>alert(1)</script>'],
        ]);
        $this->assertStringNotContainsString('<script>', json_encode($response));

        $response = (array)$this->server->process(['id' => 2, 'method' => '<img src=x>']);
        $this->assertSame(-32601, $response['error']['code']);
        $this->assertStringNotContainsString('<img', json_encode($response));
    }

    public function testMalformedParamsAreHandled(): void
    {
        $response = (array)$this->server->process(['id' => 3, 'method' => 'tools/call', 'params' => 'nope']);

        $this->assertArrayHasKey('error', $response);
    }
}
