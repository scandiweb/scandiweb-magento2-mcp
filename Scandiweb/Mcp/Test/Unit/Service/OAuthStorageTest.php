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
use Scandiweb\Mcp\Service\OAuthStorage;

/**
 * Authorization codes: hashed at rest, single use, never honoured after expiry.
 */
class OAuthStorageTest extends TestCase
{
    /** @var AdapterInterface&MockObject */
    private $connection;

    /** @var Select&MockObject */
    private $select;

    /** @var Config&MockObject */
    private $config;

    private OAuthStorage $storage;

    protected function setUp(): void
    {
        $this->select = $this->createMock(Select::class);
        foreach (['from', 'where', 'forUpdate', 'order', 'limit'] as $method) {
            $this->select->method($method)->willReturnSelf();
        }

        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('select')->willReturn($this->select);

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $this->config = $this->createMock(Config::class);
        $this->config->method('getAuthorizationCodeLifetime')->willReturn(600);
        $this->config->method('getMaxPendingClients')->willReturn(500);

        $this->storage = new OAuthStorage($resource, $this->config);
    }

    public function testCodeIsStoredAsHashNotPlaintext(): void
    {
        $inserted = null;
        $this->connection->expects($this->once())->method('insert')
            ->willReturnCallback(function ($table, array $data) use (&$inserted) {
                $inserted = $data;

                return 1;
            });

        $code = $this->storage->createAuthCode([
            'client_id'             => 'mcp-abc',
            'admin_id'              => 7,
            'redirect_uri'          => 'https://claude.ai/cb',
            'code_challenge'        => str_repeat('a', 43),
            'code_challenge_method' => 'S256',
        ]);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $code);
        $this->assertSame(hash('sha256', $code), $inserted['code']);
        $this->assertNotSame($code, $inserted['code']);
        $this->assertEqualsWithDelta(time() + 600, $inserted['expires_at'], 2);
    }

    public function testConsumeLooksUpByHashLocksAndDeletesInOneTransaction(): void
    {
        $code = 'plain-code';
        $row  = ['entity_id' => '42', 'client_id' => 'mcp-abc', 'expires_at' => (string)(time() + 60)];

        $this->select->expects($this->once())->method('where')->with('code = ?', hash('sha256', $code))->willReturnSelf();
        $this->select->expects($this->once())->method('forUpdate')->with(true)->willReturnSelf();
        $this->connection->expects($this->once())->method('beginTransaction');
        $this->connection->expects($this->once())->method('fetchRow')->willReturn($row);
        $this->connection->expects($this->once())->method('delete')
            ->with(OAuthStorage::T_CODE, ['entity_id = ?' => 42])->willReturn(1);
        $this->connection->expects($this->once())->method('commit');
        $this->connection->expects($this->never())->method('rollBack');

        $this->assertSame($row, $this->storage->consumeAuthCode($code));
    }

    public function testUnknownCodeReturnsNull(): void
    {
        $this->connection->method('fetchRow')->willReturn(false);
        $this->connection->expects($this->never())->method('delete');
        $this->connection->expects($this->once())->method('commit');

        $this->assertNull($this->storage->consumeAuthCode('nope'));
    }

    public function testEmptyCodeNeverTouchesTheDatabase(): void
    {
        $this->connection->expects($this->never())->method('fetchRow');

        $this->assertNull($this->storage->consumeAuthCode(''));
    }

    public function testCodeIsSingleUse(): void
    {
        $row = ['entity_id' => '42', 'expires_at' => (string)(time() + 60)];
        // First redemption sees the row; the second finds nothing because it was deleted.
        $this->connection->method('fetchRow')->willReturnOnConsecutiveCalls($row, false);
        $this->connection->expects($this->once())->method('delete')->willReturn(1);

        $this->assertSame($row, $this->storage->consumeAuthCode('code'));
        $this->assertNull($this->storage->consumeAuthCode('code'));
    }

    public function testLosingADeleteRaceReturnsNull(): void
    {
        // Row was read but another request deleted it first: must not be honoured.
        $this->connection->method('fetchRow')->willReturn(['entity_id' => '42', 'expires_at' => (string)(time() + 60)]);
        $this->connection->method('delete')->willReturn(0);

        $this->assertNull($this->storage->consumeAuthCode('code'));
    }

    public function testExpiredCodeIsDeletedAndRejected(): void
    {
        $this->connection->method('fetchRow')->willReturn(['entity_id' => '42', 'expires_at' => (string)(time() - 1)]);
        $this->connection->expects($this->once())->method('delete')->willReturn(1);

        $this->assertNull($this->storage->consumeAuthCode('code'));
    }

    public function testDatabaseErrorRollsBackAndPropagates(): void
    {
        $this->connection->method('fetchRow')->willThrowException(new \RuntimeException('db down'));
        $this->connection->expects($this->once())->method('rollBack');
        $this->connection->expects($this->never())->method('commit');

        $this->expectException(\RuntimeException::class);
        $this->storage->consumeAuthCode('code');
    }

    public function testClientNameIsSanitisedAndCapped(): void
    {
        $inserted = null;
        $this->connection->method('insert')->willReturnCallback(function ($table, array $data) use (&$inserted) {
            $inserted = $data;

            return 1;
        });
        $this->connection->method('fetchOne')->willReturn('1');

        $client = $this->storage->createClient("  Claude\r\n\x00" . str_repeat('x', 300), ['https://claude.ai/cb']);

        $this->assertStringStartsWith('mcp-', $client['client_id']);
        $this->assertSame(OAuthStorage::MAX_CLIENT_NAME_LENGTH, strlen((string)$inserted['client_name']));
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F]/', (string)$inserted['client_name']);
        $this->assertSame('["https://claude.ai/cb"]', str_replace('\\/', '/', $inserted['redirect_uris']));
        $this->assertNull($inserted['client_secret']);
    }

    public function testAtTheCapTheOldestPendingClientMakesRoom(): void
    {
        $this->connection->method('fetchOne')->willReturn('500'); // cap is 500
        $this->select->expects($this->once())->method('limit')->with(1)->willReturnSelf();
        $this->connection->method('fetchCol')->willReturn(['1']);
        $this->connection->expects($this->once())->method('delete')
            ->with(OAuthStorage::T_CLIENT, ['entity_id IN (?)' => ['1']])->willReturn(1);
        $this->connection->expects($this->once())->method('insert')->willReturn(1);

        $this->assertNotNull($this->storage->createClient('Claude', ['https://claude.ai/cb']));
    }

    public function testOnlyClientsOlderThanTheGracePeriodAreEvicted(): void
    {
        $this->connection->method('fetchOne')->willReturn('503');
        $this->connection->method('fetchCol')->willReturn([]);
        $conditions = [];
        $this->select->method('where')->willReturnCallback(function ($condition, $value = null) use (&$conditions) {
            $conditions[$condition] = $value;

            return $this->select;
        });

        $this->storage->createClient('Claude', ['https://claude.ai/cb']);

        $this->assertArrayHasKey('created_at < ?', $conditions);
        $cutoff = strtotime($conditions['created_at < ?'] . ' UTC');
        $this->assertEqualsWithDelta(time() - 900, $cutoff, 5, 'a client registered minutes ago is never evicted');
    }

    /**
     * A burst of registrations: nothing is old enough to drop, so the consent
     * screen an admin has open keeps working and the new client is still accepted.
     */
    public function testABurstNeitherEvictsYoungClientsNorBlocksRegistration(): void
    {
        $this->connection->method('fetchOne')->willReturn('700');
        $this->connection->method('fetchCol')->willReturn([]);
        $this->connection->expects($this->never())->method('delete');
        $this->connection->expects($this->once())->method('insert')->willReturn(1);

        $this->assertNotNull($this->storage->createClient('Claude', ['https://claude.ai/cb']));
    }

    public function testRegistrationIsRefusedAtTheHardCeiling(): void
    {
        $this->connection->method('fetchOne')->willReturn('2000'); // 4 x cap
        $this->connection->method('fetchCol')->willReturn([]);
        $this->connection->expects($this->never())->method('insert');

        $this->assertNull($this->storage->createClient('Claude', ['https://claude.ai/cb']));
    }

    public function testNoEvictionBelowTheCap(): void
    {
        $this->connection->method('fetchOne')->willReturn('499');
        $this->connection->expects($this->never())->method('fetchCol');
        $this->connection->expects($this->never())->method('delete');
        $this->connection->expects($this->once())->method('insert')->willReturn(1);

        $this->storage->createClient('Claude', ['https://claude.ai/cb']);
    }
}
