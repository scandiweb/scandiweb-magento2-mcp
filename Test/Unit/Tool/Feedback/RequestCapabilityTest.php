<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Tool\Feedback;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Model\Tool\PiiMasker;
use Scandiweb\Mcp\Tool\Feedback\RequestCapability;

class RequestCapabilityTest extends TestCase
{
    public function testStoredTextIsAnonymisedEvenForARoleThatMaySeePii(): void
    {
        $row = [];
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('insert')->willReturnCallback(function ($table, array $data) use (&$row) {
            $row = $data;
            return 1;
        });
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $auth = $this->createMock(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturn(true);
        $context = $this->createMock(McpTokenUserContext::class);
        $context->method('getIdentity')->willReturn(['client_id' => 'c1', 'admin_user_id' => 3]);

        (new RequestCapability($resource, new PiiMasker($auth, $this->createMock(\Scandiweb\Mcp\Model\Privacy\CustomerDataGuard::class)), $context))->invoke([
            'capability' => 'Send SMS to +371 2000 0000 when order ships',
            'category' => 'orders',
            'example_request' => 'Text john@example.com and 29999999 ' . str_repeat('x', 2000),
        ]);

        $json = (string)json_encode($row);
        foreach (['2000 0000', 'john@example.com', '29999999'] as $leak) {
            $this->assertStringNotContainsString($leak, $json);
        }
        $this->assertStringContainsString('Send SMS to [number]', $row['request']);
        $this->assertSame(1000, mb_strlen($row['example']));
    }
}
