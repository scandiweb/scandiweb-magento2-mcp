<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change;

use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Acl\ChangeScope;
use Scandiweb\Mcp\Model\Acl\RoleScope;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Change\ChangeRepository;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\TargetInterface;
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Clock;

class FakeTarget implements TargetInterface
{
    public array $values = ['name' => 'Shirt', 'price' => 10.0, 'enabled' => true];
    public int $applied = 0;

    public function getType(): string { return 'product'; }
    public function requiredPermission(): string { return 'Magento_Catalog::products'; }
    public function getFields(): array { return ['name' => 'string', 'price' => 'price', 'enabled' => 'bool']; }
    public function load(string $ref, ?int $storeId): array { return ['label' => 'Shirt (SKU1)', 'values' => $this->values]; }
    public ?\Throwable $throw = null;
    public function apply(string $ref, ?int $storeId, array $values): void
    {
        if ($this->throw) { throw $this->throw; }
        $this->applied++;
        $this->values = $values + $this->values;
    }
}

class FakeConfig implements TargetInterface
{
    public ?string $value = '';

    public function getType(): string { return 'config'; }
    public function requiredPermission(): string { return 'Magento_Config::config'; }
    public function getFields(): array { return ['value' => 'config']; }
    public function load(string $ref, ?int $storeId): array { return ['label' => $ref, 'values' => ['value' => $this->value]]; }
    public function apply(string $ref, ?int $storeId, array $values): void { $this->value = $values['value']; }
}

class FakeRepo extends ChangeRepository
{
    public array $rows = [];
    public function insert(array $row): string { $u = bin2hex(random_bytes(16)); $this->rows[$u] = $row + ['uuid' => $u, 'status' => 'pending', 'created_at' => 'now']; return $u; }
    public function get(string $uuid): ?array { return $this->rows[$uuid] ?? null; }
    public function pendingFor(string $type, string $ref, ?int $storeId): array
    {
        return array_values(array_filter($this->rows, fn($r) => ($r['status'] ?? '') === 'pending' && $r['target_type'] === $type
            && $r['target_ref'] === $ref && ($r['store_id'] ?? null) === $storeId));
    }
    public function transition(string $uuid, string $from, string $to, array $extra = []): bool
    {
        if (($this->rows[$uuid]['status'] ?? null) !== $from) { return false; }
        $this->rows[$uuid] = ['status' => $to] + $extra + $this->rows[$uuid];
        return true;
    }
}

class ChangeServiceTest extends TestCase
{
    private ?\Scandiweb\Mcp\Model\Catalog\SingleStoreView $singleStore = null;

    public function testOneStoreViewProposesForAllStoreViewsAndSaysSo(): void
    {
        $sm = $this->createMock(\Magento\Store\Model\StoreManagerInterface::class);
        $sm->method('hasSingleStore')->willReturn(true);
        $this->singleStore = new \Scandiweb\Mcp\Model\Catalog\SingleStoreView($sm);
        $result = $this->propose(['price' => '12.5']);
        $this->assertNull($result['target']['store_id']);
        $this->assertNull(end($this->repo->rows)['store_id'], 'stored as All Store Views, which is what Magento saves');
        $this->assertStringContainsString('only one store view', $result['warnings'][0]);
    }

    private static function ukOnly(): RoleScope
    {
        return RoleScope::limited([2], [], [2 => ['website_id' => 2, 'group_id' => 2], 3 => ['website_id' => 3, 'group_id' => 3]],
            [2 => ['website_id' => 2, 'root_category_id' => 2], 3 => ['website_id' => 3, 'root_category_id' => 2]]);
    }

    public function testRestrictedProposerInScopeIsCheckedAndAllowed(): void
    {
        $this->roleScopes[7] = self::ukOnly();
        $result = $this->propose();
        $this->assertSame('pending', $result['status']);
        $this->assertSame([['product', 'SKU1', 2, ['price' => '12.5']]], $this->scopeChecks);
    }

    public function testRestrictedProposerOutsideScopeIsRefusedAndNothingStored(): void
    {
        $this->roleScopes[7] = self::ukOnly();
        try {
            $this->service()->propose($this->identity, 'catalog_product_update', 'product', 'SKU1', 3, ['price' => '12.5'], null);
            $this->fail('expected refusal');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('role scopes', $e->getMessage());
        }
        $this->assertSame([], $this->repo->rows);
    }

    public function testFullAdminIsNeverScopeChecked(): void
    {
        $this->propose();
        $this->assertSame([], $this->scopeChecks);
    }

    public function testApprovalReChecksTheApproversScope(): void
    {
        $id = $this->propose()['change_id'];
        $this->roleScopes[9] = RoleScope::limited([3], [], [2 => ['website_id' => 2, 'group_id' => 2], 3 => ['website_id' => 3, 'group_id' => 3]],
            [2 => ['website_id' => 2, 'root_category_id' => 2], 3 => ['website_id' => 3, 'root_category_id' => 2]]);
        try {
            $this->service()->approve($id, 9, 'admin');
            $this->fail('expected refusal');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('role scopes', $e->getMessage());
        }
        $this->assertSame(0, $this->target->applied);
        $this->assertSame('pending', $this->repo->get($id)['status']);
        $this->assertFalse($this->service()->isVisibleTo($this->repo->get($id), 9));
        $this->assertTrue($this->service()->isVisibleTo($this->repo->get($id), 1));
        $this->service()->approve($id, 1, 'admin');
        $this->assertSame(1, $this->target->applied);
    }

    public function testRevertReChecksTheRevertingAdminsScope(): void
    {
        $id = $this->propose()['change_id'];
        $this->service()->approve($id, 1, 'admin');
        $this->roleScopes[9] = RoleScope::limited([3], [], [2 => ['website_id' => 2, 'group_id' => 2], 3 => ['website_id' => 3, 'group_id' => 3]],
            [2 => ['website_id' => 2, 'root_category_id' => 2], 3 => ['website_id' => 3, 'root_category_id' => 2]]);
        try {
            $this->service()->revert($id, 9);
            $this->fail('expected refusal');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('role scopes', $e->getMessage());
        }
        $this->assertSame('applied', $this->repo->get($id)['status']);
    }

    public function testAdminWithoutRoleCannotApprove(): void
    {
        $id = $this->propose()['change_id'];
        $this->roleScopes[9] = RoleScope::denied();
        $this->expectException(LocalizedException::class);
        $this->service()->approve($id, 9, 'chat');
    }

    private FakeTarget $target;
    private FakeConfig $config;
    private FakeRepo $repo;
    private bool $allowed = true;
    private int $now = 1_800_000_000;
    private array $identity = ['admin_user_id' => 7, 'client_id' => 'c1', 'scope' => 'mcp:read mcp:write', 'token_id' => 1];
    /** @var array<int, RoleScope> admin id => role scope; others unrestricted */
    private array $roleScopes = [];
    /** @var array<int, array> calls to ChangeScope::assert */
    private array $scopeChecks = [];

    private function service(): ChangeService
    {
        $this->target ??= new FakeTarget();
        $this->repo ??= new FakeRepo($this->createMock(ResourceConnection::class));
        $auth = $this->createMock(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturnCallback(fn() => $this->allowed);
        $url = $this->createMock(BackendUrl::class);
        $url->method('getUrl')->willReturn('https://shop.test/admin/scandiweb_mcp/change/view/?id=x');
        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturnCallback(fn() => $this->now);
        $adminScope = $this->createMock(AdminScope::class);
        $adminScope->method('forAdmin')->willReturnCallback(fn(int $id) => $this->roleScopes[$id] ?? RoleScope::all());
        $changeScope = $this->createMock(ChangeScope::class);
        $changeScope->method('assert')->willReturnCallback(function (string $type, RoleScope $scope, string $ref, ?int $storeId, array $values) {
            $this->scopeChecks[] = [$type, $ref, $storeId, $values];
            $scope->assert($scope->hasStore((int)$storeId));
        });
        return new ChangeService($this->repo, new TargetPool([$this->target, $this->config ??= new FakeConfig()]), $auth, $url, $clock, $this->createMock(LoggerInterface::class),
            $this->createMock(\Scandiweb\Mcp\Model\Telemetry\Policy::class), $adminScope, $changeScope, new \Scandiweb\Mcp\Model\Audit\SensitiveDataScrubber(), $this->singleStore ?? new \Scandiweb\Mcp\Model\Catalog\SingleStoreView($this->createMock(\Magento\Store\Model\StoreManagerInterface::class)), $this->createMock(\Scandiweb\Mcp\Model\Tool\PiiMasker::class));
    }

    private function propose(array $changes = ['price' => '12.5']): array
    {
        return $this->service()->propose($this->identity, 'catalog_product_update', 'product', 'SKU1', 2, $changes, 'test');
    }

    public function testASecondPendingProposalOnTheSameFieldIsFlagged(): void
    {
        $first = $this->propose(['price' => '12.5']);
        $this->assertArrayNotHasKey('warnings', $first);
        $second = $this->propose(['price' => '13', 'name' => 'Shirt 2']);
        $this->assertStringContainsString($first['change_id'] . ', still pending, also changes price', implode(' ', $second['warnings']));
    }

    public function testProposeDoesNotApply(): void
    {
        $result = $this->propose(['price' => '12.5', 'name' => 'Shirt']);
        $this->assertSame('pending', $result['status']);
        $this->assertSame(['price' => ['before' => 10.0, 'after' => 12.5]], $result['diff'], 'unchanged fields are dropped');
        $this->assertSame(0, $this->target->applied);
        $this->assertStringContainsString('change/view', $result['review_url']);
    }

    public function testUnknownFieldIsRejected(): void
    {
        $this->expectException(LocalizedException::class);
        $this->propose(['custom_layout_update' => '<script/>']);
    }

    public function testNoOpIsRejected(): void
    {
        $this->expectException(LocalizedException::class);
        $this->propose(['price' => 10]);
    }

    public function testInvalidPriceIsRejected(): void
    {
        $this->expectException(LocalizedException::class);
        $this->propose(['price' => -5]);
    }

    public function testApproveApplies(): void
    {
        $id = $this->propose()['change_id'];
        $result = $this->service()->approve($id, 1, 'admin');
        $this->assertSame('applied', $result['status']);
        $this->assertSame(12.5, $this->target->values['price']);
    }

    public function testApproveTwiceFails(): void
    {
        $id = $this->propose()['change_id'];
        $this->service()->approve($id, 1, 'admin');
        $this->expectException(LocalizedException::class);
        $this->service()->approve($id, 1, 'admin');
    }

    public function testConflictBlocksApply(): void
    {
        $id = $this->propose()['change_id'];
        $this->target->values['price'] = 11.0; // someone edited it in admin meanwhile
        try {
            $this->service()->approve($id, 1, 'admin');
            $this->fail('expected conflict');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('changed by someone else', $e->getMessage());
        }
        $this->assertSame(0, $this->target->applied);
        $this->assertSame('failed', $this->repo->rows[$id]['status']);
    }

    public function testApproverNeedsAcl(): void
    {
        $id = $this->propose()['change_id'];
        $this->allowed = false;
        $this->expectException(LocalizedException::class);
        $this->service()->approve($id, 1, 'admin');
    }

    public function testExpiredCannotBeApproved(): void
    {
        $id = $this->propose()['change_id'];
        $this->now += ChangeService::TTL + 1;
        $this->expectException(LocalizedException::class);
        $this->service()->approve($id, 1, 'admin');
    }

    public function testRejectNeverApplies(): void
    {
        $id = $this->propose()['change_id'];
        $this->assertSame('rejected', $this->service()->reject($id, 1, 'admin')['status']);
        $this->assertSame(0, $this->target->applied);
    }

    public function testRevertRestoresBefore(): void
    {
        $id = $this->propose()['change_id'];
        $this->service()->approve($id, 1, 'admin');
        $this->assertSame('reverted', $this->service()->revert($id, 1)['status']);
        $this->assertSame(10.0, $this->target->values['price']);
    }

    public function testLongStoredTextDoesNotBlockOtherChanges(): void
    {
        $this->service();
        $this->target->values['name'] = str_repeat('a', 70000);
        $id = $this->propose()['change_id'];
        $this->service()->approve($id, 1, 'admin');
        $this->assertSame('reverted', $this->service()->revert($id, 1)['status']);
        try {
            $this->propose(['name' => str_repeat('b', 70000)]);
            $this->fail('long proposed text accepted');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('name is too long', $e->getMessage());
        }
    }

    public function testStoredTextTooBigToKeepIsRefusedNamingTheField(): void
    {
        $this->service();
        $this->target->values['name'] = str_repeat('a', 17_000_000);
        $this->expectExceptionMessage('"name" holds too much text');
        $this->propose(['name' => 'Shirt']);
    }

    public function testConfigKeepsEmptyValueApartFromInherited(): void
    {
        $svc = $this->service();
        $c = $svc->propose($this->identity, 'config_update', 'config', 'a/b/c@default:0', null, ['value' => null], null);
        $this->assertSame(['value' => ['before' => '', 'after' => null]], $c['diff']);
        $svc->approve($c['change_id'], 1, 'admin');
        $this->assertNull($this->config->value);
        $svc->revert($c['change_id'], 1);
        $this->assertSame('', $this->config->value, 'revert puts the empty value back, not "inherit"');

        $this->config->value = null;
        $c = $svc->propose($this->identity, 'config_update', 'config', 'a/b/c@default:0', null, ['value' => ''], null);
        $this->assertSame(['value' => ['before' => null, 'after' => '']], $c['diff']);
    }

    public function testRevertRefusesWhenEditedAfterwards(): void
    {
        $id = $this->propose()['change_id'];
        $this->service()->approve($id, 1, 'admin');
        $this->target->values['price'] = 99.0;
        $this->expectException(LocalizedException::class);
        $this->service()->revert($id, 1);
    }

    public function testApplyFailureShowsMagentosScrubbedMessageNotATrace(): void
    {
        $id = $this->propose()['change_id'];
        $this->target->throw = new \RuntimeException("SQLSTATE[23000]: Duplicate entry 'jane@example.com' for key 'EMAIL'\n#0 /var/www/vendor/x.php(12)");
        try {
            $this->service()->approve($id, 1, 'admin');
            $this->fail('expected failure');
        } catch (LocalizedException $e) {
            $this->assertMatchesRegularExpression("/^Not applied: Internal error: SQLSTATE\\[23000\\]: Duplicate entry '\\[email\\]' for key 'EMAIL' \\(ref [0-9a-f]{8}\\)$/", $e->getMessage());
        }
        $stored = $this->repo->get($id);
        $this->assertSame('failed', $stored['status']);
        $this->assertStringContainsString("Duplicate entry '[email]'", $stored['error']);
        $this->assertStringNotContainsString('jane@', $stored['error']);
        $this->assertStringNotContainsString('#0', $stored['error']);
    }

    public function testRevertFailureShowsMagentosMessage(): void
    {
        $id = $this->propose()['change_id'];
        $this->service()->approve($id, 1, 'admin');
        $this->target->throw = new \DomainException('Unique constraint violation found');
        $this->expectExceptionMessageMatches('/^Revert failed: Internal error: Unique constraint violation found \\(ref [0-9a-f]{8}\\)$/');
        $this->service()->revert($id, 1);
    }
}
