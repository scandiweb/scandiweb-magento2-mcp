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
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Change\ActionTargetInterface;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Clock;

class FakeAction implements ActionTargetInterface
{
    public int $runs = 0;
    public function getType(): string { return 'api_call'; }
    public function requiredPermission(): string { return 'Scandiweb_Mcp::use'; }
    public function getFields(): array { return ['method' => 'text', 'path' => 'text', 'body' => 'text']; }
    public function load(string $ref, ?int $storeId): array { return ['label' => $ref, 'values' => []]; }
    public function apply(string $ref, ?int $storeId, array $values): void { $this->execute($values); }
    public function requiredPermissionsFor(array $payload): array { return ['Magento_SalesRule::quote']; }
    public function execute(array $payload): mixed { $this->runs++; return ['rule_id' => 42]; }
}

class FakeRevertibleAction extends FakeAction implements \Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface
{
    public int $reverts = 0;
    public mixed $revertedWith = null;
    public function getType(): string { return 'sales_order_action'; }
    public function isRevertible(array $payload): bool { return ($payload['action'] ?? '') === 'hold'; }
    public function getRevertAclResourcesFor(array $payload): array { return ['Magento_Sales::unhold']; }
    public function revertAction(array $payload, mixed $result = null): mixed { $this->reverts++; $this->revertedWith = $result; return ['note' => 'Rule #42 deleted.']; }
}

class ActionChangeTest extends TestCase
{
    private array $acl = ['Magento_SalesRule::quote'];

    private function service(FakeAction $action, FakeRepo $repo): ChangeService
    {
        $auth = $this->createMock(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturnCallback(fn($r) => in_array($r, $this->acl, true));
        $url = $this->createMock(BackendUrl::class);
        $url->method('getUrl')->willReturn('https://shop.test/admin/x');
        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturn(1_800_000_000);
        return new ChangeService($repo, new TargetPool([$action]), $auth, $url, $clock, $this->createMock(LoggerInterface::class), $this->createMock(\Scandiweb\Mcp\Model\Telemetry\Policy::class),
            $this->allScope(), $this->createMock(\Scandiweb\Mcp\Model\Acl\ChangeScope::class), new \Scandiweb\Mcp\Model\Audit\SensitiveDataScrubber(), $this->singleStore ?? new \Scandiweb\Mcp\Model\Catalog\SingleStoreView($this->createMock(\Magento\Store\Model\StoreManagerInterface::class)), new \Scandiweb\Mcp\Model\Tool\PiiMasker($auth, $this->createMock(\Scandiweb\Mcp\Model\Privacy\CustomerDataGuard::class)));
    }

    public function testProposeApproveRunsOnceAndStoresResult(): void
    {
        $action = new FakeAction();
        $repo = new FakeRepo($this->createMock(ResourceConnection::class));
        $svc = $this->service($action, $repo);
        $c = $svc->proposeAction(['client_id' => 'c', 'admin_user_id' => 1], 'api_propose', 'api_call', 'POST /V1/salesRules', 'Create rule', ['method' => 'POST', 'path' => '/V1/salesRules', 'body' => '{}'], null);
        $this->assertSame(0, $action->runs, 'proposing never runs the call');
        $approved = $svc->approve($c['change_id'], 1, 'admin');
        $this->assertSame('applied', $approved['status']);
        $this->assertSame(1, $action->runs);
        $this->assertSame(['rule_id' => 42], json_decode($repo->rows[$c['change_id']]['result'], true));
    }

    public function testApiCallResultIsScrubbedForRolesWithoutPii(): void
    {
        $action = new class extends FakeAction {
            public function execute(array $payload): mixed { return ['id' => 5, 'email' => 'jane@shop.test', 'note' => 'mail jane@shop.test']; }
        };
        $repo = new FakeRepo($this->createMock(ResourceConnection::class));
        $svc = $this->service($action, $repo);
        $c = $svc->proposeAction(['client_id' => 'c', 'admin_user_id' => 1], 'api_propose', 'api_call', 'GET /V1/x', 'x', ['method' => 'POST', 'path' => '/V1/x', 'body' => '{}'], null);
        $this->assertSame(['id' => 5, 'email' => '[redacted]', 'note' => \Scandiweb\Mcp\Model\Privacy\UnknownFields::HIDDEN], $svc->approve($c['change_id'], 1, 'admin')['result']);
        $this->acl[] = 'Scandiweb_Mcp::pii';
        $this->assertSame('jane@shop.test', $this->service($action, $repo)->present($repo->get($c['change_id']))['result']['email']);
    }

    public function testApproverNeedsRouteAcl(): void
    {
        $this->acl = [];
        $action = new FakeAction();
        $repo = new FakeRepo($this->createMock(ResourceConnection::class));
        $svc = $this->service($action, $repo);
        $c = $svc->proposeAction(['client_id' => 'c', 'admin_user_id' => 1], 'api_propose', 'api_call', 'POST /V1/salesRules', 'x', ['method' => 'POST', 'path' => '/V1/salesRules', 'body' => '{}'], null);
        $this->expectException(LocalizedException::class);
        $svc->approve($c['change_id'], 1, 'admin');
    }

    public function testNoAutomaticRevert(): void
    {
        $action = new FakeAction();
        $repo = new FakeRepo($this->createMock(ResourceConnection::class));
        $svc = $this->service($action, $repo);
        $c = $svc->proposeAction(['client_id' => 'c', 'admin_user_id' => 1], 'api_propose', 'api_call', 'POST /V1/salesRules', 'x', ['method' => 'POST', 'path' => '/V1/salesRules', 'body' => '{}'], null);
        $svc->approve($c['change_id'], 1, 'admin');
        $this->expectException(LocalizedException::class);
        $svc->revert($c['change_id'], 1);
    }

    public function testRevertibleActionRunsItsOppositeOnRevert(): void
    {
        $this->acl = ['Magento_SalesRule::quote', 'Magento_Sales::unhold'];
        $action = new FakeRevertibleAction();
        $repo = new FakeRepo($this->createMock(ResourceConnection::class));
        $svc = $this->service($action, $repo);
        $c = $svc->proposeAction(['client_id' => 'c', 'admin_user_id' => 1], 'sales_order_hold', 'sales_order_action', '1', 'Hold', ['action' => 'hold'], null);
        $svc->approve($c['change_id'], 1, 'admin');
        $this->assertTrue($svc->canRevert($repo->rows[$c['change_id']]));
        $reverted = $svc->revert($c['change_id'], 1);
        $this->assertSame('reverted', $reverted['status']);
        $this->assertSame(1, $action->reverts);
        $this->assertSame(['rule_id' => 42], $action->revertedWith, 'revert gets what the action returned (e.g. the created id)');
        $this->assertStringContainsString('Rule #42 deleted.', (string)$reverted['error']);
    }

    public function testOneWayActionCannotBeReverted(): void
    {
        $action = new FakeRevertibleAction();
        $repo = new FakeRepo($this->createMock(ResourceConnection::class));
        $svc = $this->service($action, $repo);
        $c = $svc->proposeAction(['client_id' => 'c', 'admin_user_id' => 1], 'sales_order_cancel', 'sales_order_action', '1', 'Cancel', ['action' => 'cancel'], null);
        $svc->approve($c['change_id'], 1, 'admin');
        $this->assertFalse($svc->canRevert($repo->rows[$c['change_id']]));
        $this->expectExceptionMessage('This action cannot be undone.');
        $svc->revert($c['change_id'], 1);
    }

    public function testRevertNeedsTheOppositeAcl(): void
    {
        $action = new FakeRevertibleAction();
        $repo = new FakeRepo($this->createMock(ResourceConnection::class));
        $svc = $this->service($action, $repo);
        $c = $svc->proposeAction(['client_id' => 'c', 'admin_user_id' => 1], 'sales_order_hold', 'sales_order_action', '1', 'Hold', ['action' => 'hold'], null);
        $svc->approve($c['change_id'], 1, 'admin');
        $this->expectExceptionMessage('Magento_Sales::unhold');
        $svc->revert($c['change_id'], 1);
    }

    private function allScope(): \Scandiweb\Mcp\Model\Acl\AdminScope
    {
        $scope = $this->createMock(\Scandiweb\Mcp\Model\Acl\AdminScope::class);
        $scope->method('forAdmin')->willReturn(\Scandiweb\Mcp\Model\Acl\RoleScope::all());
        return $scope;
    }
}
