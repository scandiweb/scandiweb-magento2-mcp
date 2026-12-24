<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Observer;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\User\Model\User;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Observer\RevokeTokensOnAdminChange;

class RevokeTokensOnAdminChangeTest extends TestCase
{
    private const SAVED = ['user_id' => 5, 'password' => 'hash-1', 'is_active' => 1, 'lock_expires' => null];

    /** @dataProvider saves */
    public function testRevokesOnlyOnSecurityChanges(array $after, bool $revoked): void
    {
        $user = $this->getMockBuilder(User::class)->disableOriginalConstructor()->onlyMethods(['getId', 'isObjectNew'])->getMock();
        $user->method('getId')->willReturn(5);
        $user->method('isObjectNew')->willReturn(false);
        $user->setData(self::SAVED);
        $user->setOrigData();
        $user->setData($after);

        $db = $this->createMock(AdapterInterface::class);
        $db->expects($revoked ? $this->once() : $this->never())->method('update');
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);

        (new RevokeTokensOnAdminChange($resource))->execute(new Observer(['event' => new Event(['object' => $user])]));
    }

    public static function saves(): array
    {
        $noPassword = self::SAVED;
        unset($noPassword['password']);
        return [
            'nothing changed' => [self::SAVED, false],
            'role edited: Magento saves without the password' => [$noPassword + ['reload_acl_flag' => 0], false],
            'new password' => [['password' => 'hash-2'] + self::SAVED, true],
            'deactivated' => [['is_active' => 0] + self::SAVED, true],
            'locked' => [['lock_expires' => '2030-01-01 00:00:00'] + self::SAVED, true],
        ];
    }
}
