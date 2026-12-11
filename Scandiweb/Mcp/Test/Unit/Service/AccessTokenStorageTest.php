<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Service;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Service\AccessTokenStorage;
use Scandiweb\Mcp\Service\OAuthStorage;

class AccessTokenStorageTest extends TestCase
{
    /** @var AdapterInterface&MockObject */
    private $connection;

    /** @var Select&MockObject */
    private $select;

    private AccessTokenStorage $storage;

    protected function setUp(): void
    {
        $this->select = $this->createMock(Select::class);
        $this->select->method('from')->willReturnSelf();
        $this->select->method('join')->willReturnSelf();
        $this->select->method('where')->willReturnSelf();

        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('select')->willReturn($this->select);

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $config = $this->createMock(Config::class);
        $config->method('getAccessTokenLifetime')->willReturn(14400);

        $this->storage = new AccessTokenStorage($resource, $config);
    }

    public function testIssuedTokenIsOpaqueAndStoredOnlyAsAHash(): void
    {
        $inserted = null;
        $this->connection->expects($this->once())->method('insert')
            ->willReturnCallback(function ($table, array $data) use (&$inserted) {
                $inserted = $data;

                return 1;
            });

        $issued = $this->storage->issue(7, 'mcp-abc', 'mcp:tools:*');

        $this->assertMatchesRegularExpression('/^mcpat_[A-Za-z0-9_-]{43}$/', $issued['token']);
        $this->assertSame(14400, $issued['expires_in']);
        $this->assertSame(hash('sha256', $issued['token']), $inserted['token_hash']);
        $this->assertNotContains($issued['token'], $inserted, 'the plaintext token is not stored');
        $this->assertSame(7, $inserted['admin_id']);
        $this->assertSame('mcp-abc', $inserted['client_id']);
        $this->assertSame(0, $inserted['revoked']);
        $this->assertEqualsWithDelta(time() + 14400, $inserted['expires_at'], 2);
        // Not a JWT: Magento's token reader has nothing to parse.
        $this->assertSame(0, substr_count($issued['token'], '.'));
    }

    public function testTwoTokensAreNeverEqual(): void
    {
        $this->connection->method('insert')->willReturn(1);

        $this->assertNotSame($this->storage->issue(7, 'mcp-abc')['token'], $this->storage->issue(7, 'mcp-abc')['token']);
    }

    public function testFindActiveLooksUpByHash(): void
    {
        $row = ['entity_id' => '5', 'admin_id' => '7', 'client_id' => 'mcp-abc', 'revoked' => '0', 'expires_at' => (string)(time() + 60)];
        $this->select->expects($this->once())->method('where')->with('t.token_hash = ?', hash('sha256', 'mcpat_x'))->willReturnSelf();
        $this->connection->method('fetchRow')->willReturn($row);

        $this->assertSame($row, $this->storage->findActive('mcpat_x'));
    }

    /**
     * Deleting a client kills its tokens even if one was issued while the delete ran.
     */
    public function testTokenIsOnlyValidWhileItsClientExists(): void
    {
        $this->select->expects($this->once())->method('join')
            ->with(['c' => OAuthStorage::T_CLIENT], 'c.client_id = t.client_id', [])->willReturnSelf();
        $this->connection->method('fetchRow')->willReturn(false);

        $this->assertNull($this->storage->findActive('mcpat_x'));
    }

    /**
     * @dataProvider inactiveRowProvider
     * @param array<string,mixed>|false $row
     */
    public function testInactiveTokensAreNotFound($row): void
    {
        $this->connection->method('fetchRow')->willReturn($row);

        $this->assertNull($this->storage->findActive('mcpat_x'));
    }

    public static function inactiveRowProvider(): array
    {
        return [
            'unknown' => [false],
            'revoked' => [['entity_id' => '5', 'revoked' => '1', 'expires_at' => (string)(time() + 60)]],
            'expired' => [['entity_id' => '5', 'revoked' => '0', 'expires_at' => (string)(time() - 1)]],
        ];
    }

    public function testForeignTokenIsNeverLookedUp(): void
    {
        $this->connection->expects($this->never())->method('fetchRow');

        $this->assertNull($this->storage->findActive('eyJhbGciOi.native.jwt'));
        $this->assertFalse($this->storage->isOwnToken('eyJhbGciOi.native.jwt'));
    }

    public function testRevokeFlagsTheTokenOnce(): void
    {
        $this->connection->expects($this->once())->method('update')
            ->with(AccessTokenStorage::T_TOKEN, ['revoked' => 1], ['entity_id = ?' => 5, 'revoked = ?' => 0])
            ->willReturn(1);

        $this->assertTrue($this->storage->revoke(5));
    }

    public function testLastUsedIsWrittenAtMostOncePerMinute(): void
    {
        $this->connection->expects($this->once())->method('update')->willReturn(1);

        $this->storage->touch(['entity_id' => '5', 'last_used_at' => (string)(time() - 10)]); // recent: skipped
        $this->storage->touch(['entity_id' => '5', 'last_used_at' => (string)(time() - 300)]); // stale: written
    }
}
