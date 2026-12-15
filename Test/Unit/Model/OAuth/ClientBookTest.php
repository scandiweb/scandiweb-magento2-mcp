<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\OAuth;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\OAuth\CimdResolver;
use Scandiweb\Mcp\Model\OAuth\ClientBook;
use Scandiweb\Mcp\Model\OAuth\RedirectMatcher;

class ClientBookTest extends TestCase
{
    private const REDIRECT = ['https://claude.ai/api/mcp/auth_callback'];

    private array $inserted = [];

    private function book(array $existingIds = [], bool $raceDuplicate = false): ClientBook
    {
        $lastValue = null;
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnCallback(function ($cond, $value) use ($select, &$lastValue) {
            $lastValue = $value;
            return $select;
        });
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturnCallback(
            function () use (&$lastValue, $existingIds) {
                return in_array($lastValue, $existingIds, true) ? $lastValue : false;
            }
        );
        $connection->method('insert')->willReturnCallback(function ($table, array $row) use ($raceDuplicate) {
            if ($raceDuplicate) {
                throw new DuplicateException('SQLSTATE[23000]: 1062 Duplicate entry');
            }
            $this->inserted[] = $row;
            return 1;
        });
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $cimd = $this->createMock(CimdResolver::class);
        $cimd->method('isCimdId')->willReturnCallback(fn(string $id) => str_starts_with($id, 'https://'));
        return new ClientBook($resource, new RedirectMatcher(), $cimd);
    }

    private function assertRefused(ClientBook $book, string $clientId, string $message): void
    {
        try {
            $book->create('Claude', self::REDIRECT, ['mcp:read'], null, $clientId);
            $this->fail('Expected the client_id "' . $clientId . '" to be refused.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertSame([], $this->inserted);
    }

    public function testRandomAndPlainCustomIdsAreCreated(): void
    {
        $book = $this->book();

        $this->assertStringStartsWith('smcp-client-', $book->create('Claude', self::REDIRECT, ['mcp:read'], 1));
        $this->assertSame('claude-desktop', $book->create('Claude', self::REDIRECT, ['mcp:read'], 1, ' claude-desktop '));
        $this->assertSame('claude-desktop', $this->inserted[1]['client_id']);
    }

    public function testTooLongIdIsRefusedWithAMessage(): void
    {
        $this->assertRefused($this->book(), str_repeat('a', 65), 'max 64 characters');
    }

    public function testIdWithSpacesOrSlashesIsRefused(): void
    {
        $this->assertRefused($this->book(), 'my client', 'only letters, digits');
        $this->assertRefused($this->book(), 'a/b', 'only letters, digits');
    }

    public function testUrlLikeIdIsRefused(): void
    {
        $this->assertRefused($this->book(), 'https://claude.ai/oauth/client.json', 'cannot be a URL');
        $this->assertRefused($this->book(), 'cimd-0123', 'cannot be a URL');
    }

    public function testDuplicateIdIsRefusedWithAMessage(): void
    {
        $this->assertRefused($this->book(['claude-desktop']), 'claude-desktop', 'already exists');
    }

    public function testDuplicateRaceAtInsertIsRefusedWithAMessage(): void
    {
        $this->assertRefused($this->book([], true), 'claude-desktop', 'already exists');
    }
}
