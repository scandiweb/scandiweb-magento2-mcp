<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\OAuth;

use Magento\Framework\App\ResourceConnection;
use Scandiweb\Mcp\Model\Clock;

class AuthCodeService
{
    private const TABLE = 'scandiweb_mcp_auth_code';
    private const TTL = 60;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Clock $clock
    ) {
    }

    public function create(string $clientId, int $adminUserId, string $redirectUri, string $scope, string $challenge): string
    {
        $code = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $connection = $this->resource->getConnection();
        $connection->delete($this->table(), ['expires_at < ?' => $this->clock->now() - 3600]);
        $connection->insert($this->table(), [
            'code_hash' => hash('sha256', $code),
            'client_id' => $clientId,
            'admin_user_id' => $adminUserId,
            'redirect_uri' => $redirectUri,
            'scope' => $scope,
            'code_challenge' => $challenge,
            'expires_at' => $this->clock->now() + self::TTL,
        ]);
        return $code;
    }

    /**
     * Single use: the conditional UPDATE lets exactly one caller win, even under concurrency.
     *
     * @return array<string, mixed>|null
     */
    public function consume(string $code): ?array
    {
        if ($code === '') {
            return null;
        }
        $hash = hash('sha256', $code);
        $connection = $this->resource->getConnection();
        $won = $connection->update(
            $this->table(),
            ['used' => 1],
            ['code_hash = ?' => $hash, 'used = ?' => 0, 'expires_at > ?' => $this->clock->now()]
        );
        if ($won !== 1) {
            return null;
        }
        $row = $connection->fetchRow($connection->select()->from($this->table())->where('code_hash = ?', $hash));
        return $row ?: null;
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
