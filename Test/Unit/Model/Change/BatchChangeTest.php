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
use Scandiweb\Mcp\Model\Change\BatchConflictException;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\CheckingTargetInterface;
use Scandiweb\Mcp\Model\Change\Target\BatchTarget;
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Clock;

class FakeRows implements CheckingTargetInterface
{
    /** @var array<string, array> */
    public array $rows = [];
    public int $writes = 0;
    public ?string $failOn = null;
    public bool $failOnce = false;

    public function __construct(int $n)
    {
        for ($i = 1; $i <= $n; $i++) {
            $this->rows['SKU' . $i] = ['price' => 10.0, 'name' => 'Shirt ' . $i];
        }
    }

    public function getType(): string { return 'row'; }
    public function requiredPermission(): string { return 'Magento_Catalog::products'; }
    public function getFields(): array { return ['price' => 'price', 'name' => 'string']; }
    public function load(string $ref, ?int $storeId): array
    {
        if (!isset($this->rows[$ref])) {
            throw new LocalizedException(__('No product with SKU "%1".', $ref));
        }
        return ['label' => $ref, 'values' => $this->rows[$ref]];
    }
    public function apply(string $ref, ?int $storeId, array $values): void
    {
        if ($ref === $this->failOn) {
            if ($this->failOnce) {
                $this->failOn = null;
            }
            throw new LocalizedException(__('write failed'));
        }
        $this->writes++;
        $this->rows[$ref] = $values + $this->rows[$ref];
    }
    public function check(array $resulting, array $changed): array
    {
        return isset($changed['price']) && $changed['price'] === 0.0 ? ['free'] : [];
    }
}

class BatchChangeTest extends TestCase
{
    private FakeRows $rows;
    private FakeRepo $repo;
    private array $identity = ['admin_user_id' => 7, 'client_id' => 'c1'];

    private function service(int $n = 3): ChangeService
    {
        $this->rows ??= new FakeRows($n);
        $this->repo ??= new FakeRepo($this->createMock(ResourceConnection::class));
        $auth = $this->createMock(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturn(true);
        $url = $this->createMock(BackendUrl::class);
        $url->method('getUrl')->willReturn('https://shop.test/x');
        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturn(1_800_000_000);
        return new ChangeService($this->repo, new TargetPool([new BatchTarget($this->rows, 'bulk')]), $auth, $url, $clock,
            $this->createMock(LoggerInterface::class), $this->createMock(\Scandiweb\Mcp\Model\Telemetry\Policy::class),
            $this->allScope(), $this->createMock(\Scandiweb\Mcp\Model\Acl\ChangeScope::class), new \Scandiweb\Mcp\Model\Audit\SensitiveDataScrubber(), $this->singleStore ?? new \Scandiweb\Mcp\Model\Catalog\SingleStoreView($this->createMock(\Magento\Store\Model\StoreManagerInterface::class)), $this->createMock(\Scandiweb\Mcp\Model\Tool\PiiMasker::class));
    }

    private function propose(array $rows): array
    {
        return $this->service()->proposeBatch($this->identity, 'bulk_tool', 'bulk', null, $rows, 'test');
    }

    private function prices(array $prices): array
    {
        $rows = [];
        foreach ($prices as $ref => $price) {
            $rows[] = ['ref' => $ref, 'changes' => ['price' => $price]];
        }
        return $rows;
    }

    public function testProposeStoresOnlyChangedRowsAndAppliesNothing(): void
    {
        $r = $this->propose($this->prices(['SKU1' => 9, 'SKU2' => 10, 'SKU3' => 0]));
        $this->assertSame('pending', $r['status']);
        $this->assertSame(2, $r['diff']['rows']);
        $this->assertSame(['price'], $r['diff']['fields']);
        $this->assertSame(['count' => 1, 'refs' => ['SKU2']], $r['skipped_unchanged']);
        $this->assertSame(['SKU3: free'], $r['warnings']);
        $this->assertSame(0, $this->rows->writes);
    }

    public function testOneInvalidRowRefusesTheWholeProposal(): void
    {
        try {
            $this->propose($this->prices(['SKU1' => 9, 'NOPE' => 5, 'SKU2' => -1]));
            $this->fail('expected refusal');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('2 of 3 rows are invalid', $e->getMessage());
            $this->assertStringContainsString('NOPE', $e->getMessage());
        }
        $this->assertSame([], $this->repo->rows);
    }

    public function testDuplicateAndOverCapAreRefused(): void
    {
        try {
            $this->propose($this->prices(['SKU1' => 9]) + [1 => ['ref' => 'SKU1', 'changes' => ['price' => 8]]]);
            $this->fail('expected duplicate refusal');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('listed twice', $e->getMessage());
        }
        $this->expectExceptionMessage('At most 500 rows');
        $this->propose(array_fill(0, 501, ['ref' => 'SKU1', 'changes' => ['price' => 1]]));
    }

    public function testApproveAppliesAllAndRevertRestoresAll(): void
    {
        $id = $this->propose($this->prices(['SKU1' => 9, 'SKU2' => 8, 'SKU3' => 7]))['change_id'];
        $this->assertSame('applied', $this->service()->approve($id, 1, 'admin')['status']);
        $this->assertSame([9.0, 8.0, 7.0], array_column($this->rows->rows, 'price'));
        $this->assertSame('reverted', $this->service()->revert($id, 1)['status']);
        $this->assertSame([10.0, 10.0, 10.0], array_column($this->rows->rows, 'price'));
    }

    public function testConflictAtApprovalAppliesNothing(): void
    {
        $id = $this->propose($this->prices(['SKU1' => 9, 'SKU2' => 8]))['change_id'];
        $this->rows->rows['SKU2']['price'] = 11.0;
        try {
            $this->service()->approve($id, 1, 'admin');
            $this->fail('expected conflict');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('SKU2 (price)', $e->getMessage());
        }
        $this->assertSame(0, $this->rows->writes);
        $this->assertSame('failed', $this->repo->rows[$id]['status']);
    }

    public function testFailurePartWayPutsWrittenRowsBack(): void
    {
        $id = $this->propose($this->prices(['SKU1' => 9, 'SKU2' => 8, 'SKU3' => 7]))['change_id'];
        $this->rows->failOn = 'SKU3';
        try {
            $this->service()->approve($id, 1, 'admin');
            $this->fail('expected failure');
        } catch (LocalizedException) {
        }
        $this->rows->failOn = null;
        $this->assertSame(10.0, $this->rows->rows['SKU1']['price']);
        $this->assertSame(10.0, $this->rows->rows['SKU2']['price']);
        $this->assertSame('failed', $this->repo->rows[$id]['status']);
    }

    public function testRevertFailingPartWayPutsTheApprovedValuesBack(): void
    {
        $id = $this->propose($this->prices(['SKU1' => 9, 'SKU2' => 8, 'SKU3' => 7]))['change_id'];
        $this->service()->approve($id, 1, 'admin');
        $this->rows->failOn = 'SKU3';
        $this->rows->failOnce = true;
        try {
            $this->service()->revert($id, 1);
            $this->fail('expected failure');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('Nothing was reverted', $e->getMessage());
        }
        $this->assertSame([9.0, 8.0, 7.0], array_column($this->rows->rows, 'price'));
        $this->assertSame('applied', $this->repo->rows[$id]['status']);
        $this->assertSame('reverted', $this->service()->revert($id, 1)['status'], 'a later revert still works');
    }

    public function testRevertWhoseRestoreAlsoFailsIsMarkedFailed(): void
    {
        $id = $this->propose($this->prices(['SKU1' => 9, 'SKU2' => 8, 'SKU3' => 7]))['change_id'];
        $this->service()->approve($id, 1, 'admin');
        $this->rows->failOn = 'SKU3';
        try {
            $this->service()->revert($id, 1);
            $this->fail('expected failure');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('Check these rows by hand: SKU1; SKU2; SKU3.', $e->getMessage());
        }
        $this->assertSame('failed', $this->repo->rows[$id]['status']);
        $this->assertStringContainsString('SKU1; SKU2; SKU3', $this->repo->rows[$id]['error']);
    }

    public function testRevertWithConflictIsRefusedThenRevertsTheRest(): void
    {
        $id = $this->propose($this->prices(['SKU1' => 9, 'SKU2' => 8, 'SKU3' => 7]))['change_id'];
        $this->service()->approve($id, 1, 'admin');
        $this->rows->rows['SKU2']['price'] = 5.0;
        try {
            $this->service()->revert($id, 1);
            $this->fail('expected conflict');
        } catch (BatchConflictException $e) {
            $this->assertStringContainsString('1 of 3 rows', $e->getMessage());
            $this->assertStringContainsString('SKU2 (price)', $e->getMessage());
        }
        $this->assertSame(9.0, $this->rows->rows['SKU1']['price'], 'nothing reverted on refusal');
        $this->assertSame('reverted', $this->service()->revert($id, 1, true)['status']);
        $this->assertSame([10.0, 5.0, 10.0], array_column($this->rows->rows, 'price'));
        $this->assertStringContainsString('Reverted 2 of 3 rows', $this->repo->rows[$id]['error']);
    }

    public function testChatDiffShowsFirstRowsOnly(): void
    {
        $this->service(30);
        $prices = [];
        for ($i = 1; $i <= 30; $i++) {
            $prices['SKU' . $i] = 5;
        }
        $diff = $this->propose($this->prices($prices))['diff'];
        $this->assertCount(20, $diff['first_rows']);
        $this->assertSame(10, $diff['more_rows']);
        $this->assertSame(['before' => 10.0, 'after' => 5.0], $diff['first_rows'][0]['changes']['price']);
    }

    private function allScope(): \Scandiweb\Mcp\Model\Acl\AdminScope
    {
        $scope = $this->createMock(\Scandiweb\Mcp\Model\Acl\AdminScope::class);
        $scope->method('forAdmin')->willReturn(\Scandiweb\Mcp\Model\Acl\RoleScope::all());
        return $scope;
    }
}
