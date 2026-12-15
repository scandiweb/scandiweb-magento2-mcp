<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Server;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Compat\CompatReport;
use Scandiweb\Mcp\Model\Compat\ModuleVersion;
use Scandiweb\Mcp\Model\Prompt\PromptLibrary;
use Scandiweb\Mcp\Model\Server\JsonRpcHandler;
use Scandiweb\Mcp\Model\Tool\ToolExecutor;
use Scandiweb\Mcp\Model\Tool\UnknownToolException;

class JsonRpcHandlerTest extends TestCase
{
    private array $identity = ['admin_user_id' => 1, 'client_id' => 'c', 'scope' => 'mcp:read', 'token_id' => 1];
    private array $notices = [];

    private function handler(?\Throwable $callThrows = null, array $tools = [['name' => 't']]): JsonRpcHandler
    {
        $executor = $this->createMock(ToolExecutor::class);
        $executor->method('listTools')->willReturn($tools);
        $executor->method('call')->willReturnCallback(function () use ($callThrows) {
            if ($callThrows) {
                throw $callThrows;
            }
            return ['content' => [], 'isError' => false];
        });
        $compat = $this->createMock(CompatReport::class);
        $compat->method('notices')->willReturn($this->notices);
        return new JsonRpcHandler($executor, $this->createMock(LoggerInterface::class), new PromptLibrary(), new ModuleVersion(), $compat);
    }

    public function testInitializeNegotiatesVersion(): void
    {
        $r = $this->handler()->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18']], $this->identity, null);
        $this->assertSame('2025-06-18', $r['result']['protocolVersion']);
        $this->assertArrayHasKey('tools', $r['result']['capabilities']);
        $this->assertArrayHasKey('prompts', $r['result']['capabilities']);

        $r = $this->handler()->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params' => ['protocolVersion' => '1999-01-01']], $this->identity, null);
        $this->assertSame(JsonRpcHandler::SUPPORTED_VERSIONS[0], $r['result']['protocolVersion']);
        $this->assertSame(ModuleVersion::RELEASE, $r['result']['serverInfo']['version']);
        $this->assertStringNotContainsString('Note:', $r['result']['instructions']);

        $this->notices = ['AI connector update available: 2.1.0 (installed 2.0.0).'];
        $r = $this->handler()->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []], $this->identity, null);
        $this->assertStringContainsString('Note: AI connector update available: 2.1.0', $r['result']['instructions']);
    }

    public function testToolsList(): void
    {
        $r = $this->handler()->handle(['jsonrpc' => '2.0', 'id' => 'a', 'method' => 'tools/list'], $this->identity, null);
        $this->assertSame([['name' => 't']], $r['result']['tools']);
    }

    public function testNotificationsGetNoResponse(): void
    {
        $this->assertNull($this->handler()->handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $this->identity, null));
    }

    public function testUnknownMethod(): void
    {
        $r = $this->handler()->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/list'], $this->identity, null);
        $this->assertSame(-32601, $r['error']['code']);
    }

    public function testBatchAndGarbageAreRejected(): void
    {
        $this->assertSame(-32600, $this->handler()->handle([['jsonrpc' => '2.0']], $this->identity, null)['error']['code']);
        $this->assertSame(-32600, $this->handler()->handle('x', $this->identity, null)['error']['code']);
        $this->assertSame(-32600, $this->handler()->handle(['jsonrpc' => '1.0', 'id' => 1, 'method' => 'ping'], $this->identity, null)['error']['code']);
    }

    public function testUnknownToolIsProtocolError(): void
    {
        $r = $this->handler(new UnknownToolException('Unknown tool: x'))->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'x']], $this->identity, null);
        $this->assertSame(-32602, $r['error']['code']);
    }

    public function testInternalErrorsDoNotLeak(): void
    {
        $r = $this->handler(new \RuntimeException('SQLSTATE[42S02] secret'))->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'x']], $this->identity, null);
        $this->assertSame(-32603, $r['error']['code']);
        $this->assertStringNotContainsString('SQLSTATE', json_encode($r));
    }

    public function testArgumentsMustBeObject(): void
    {
        $r = $this->handler()->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'x', 'arguments' => [1, 2]]], $this->identity, null);
        $this->assertSame(-32602, $r['error']['code']);
    }

    public function testPromptsListFollowsAvailableTools(): void
    {
        $r = $this->handler(null, [['name' => 'sales_order_investigate'], ['name' => 'health_overview']])
            ->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'prompts/list'], $this->identity, null);
        $this->assertSame(['investigate_order', 'store_health_check'], array_column($r['result']['prompts'], 'name'));

        $r = $this->handler()->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'prompts/list'], $this->identity, null);
        $this->assertSame([], $r['result']['prompts']);
    }

    public function testPromptsGet(): void
    {
        $h = $this->handler(null, [['name' => 'sales_order_investigate']]);
        $r = $h->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'prompts/get',
            'params' => ['name' => 'investigate_order', 'arguments' => ['increment_id' => '000000123']]], $this->identity, null);
        $this->assertSame('user', $r['result']['messages'][0]['role']);
        $this->assertStringContainsString('sales_order_investigate with increment_id "000000123"', $r['result']['messages'][0]['content']['text']);

        $r = $h->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'prompts/get',
            'params' => ['name' => 'investigate_order']], $this->identity, null);
        $this->assertSame(-32602, $r['error']['code']);
        $r = $h->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'prompts/get',
            'params' => ['name' => 'store_health_check']], $this->identity, null);
        $this->assertSame(-32602, $r['error']['code'], 'hidden prompt is unknown');
    }
}
