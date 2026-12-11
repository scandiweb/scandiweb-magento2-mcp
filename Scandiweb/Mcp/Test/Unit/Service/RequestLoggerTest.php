<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Service;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Service\RequestLogger;

class RequestLoggerTest extends TestCase
{
    public function testToolCallLineCarriesIdentityActionAndEntityIds(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('isLoggingEnabled')->willReturn(true);
        $config->method('getLogLevel')->willReturn('basic');

        $logged = null;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->willReturnCallback(function ($message, array $context) use (&$logged) {
            $logged = [$message, $context];
        });

        (new RequestLogger($logger, $config))->logToolCall(
            'scandiweb_mcpcontent_cmspage',
            false,
            null,
            ['action' => 'create', 'store_id' => [0], 'data' => ['content' => '<p>secret body</p>'], 'identifier' => 'black-friday'],
            ['success' => true, 'data' => ['page_id' => 44, 'message' => 'Saved.']],
            ['admin_id' => 7, 'client_id' => 'mcp-abc', 'auth' => 'oauth', 'ip' => '203.0.113.7']
        );

        [$message, $context] = $logged;
        $this->assertSame('tools/call', $message);
        $this->assertSame(7, $context['admin_id']);
        $this->assertSame('mcp-abc', $context['client_id']);
        $this->assertSame('scandiweb_mcpcontent_cmspage', $context['tool']);
        $this->assertSame('create', $context['action']);
        $this->assertSame(['store_id' => [0], 'identifier' => 'black-friday', 'page_id' => 44], $context['entity']);
        $this->assertArrayNotHasKey('arguments', $context, 'content is logged at debug level only');
    }

    public function testNothingIsWrittenWhenDisabledExceptErrors(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('isLoggingEnabled')->willReturn(false);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('info');
        $logger->expects($this->once())->method('error');

        $requestLogger = new RequestLogger($logger, $config);
        $requestLogger->logToolCall('tool', false, null);
        $requestLogger->logAuth(true, 7, null, '203.0.113.7');
        $requestLogger->logOAuth('token_issued', ['admin_id' => 7]);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $requestLogger->logException('MCP tools/call', new \RuntimeException('boom')));
    }
}
