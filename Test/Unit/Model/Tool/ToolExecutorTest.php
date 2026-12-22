<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Tool;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Api\ConnectorToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Acl\RoleScope;
use Scandiweb\Mcp\Model\Audit\CallJournal;
use Scandiweb\Mcp\Model\Compat\Environment;
use Scandiweb\Mcp\Model\Compat\ToolAvailability;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Tool\SchemaValidator;
use Scandiweb\Mcp\Model\Tool\ToolExecutor;
use Scandiweb\Mcp\Model\Tool\ToolBox;
use Scandiweb\Mcp\Model\Tool\UnknownToolException;

class ToolExecutorTest extends TestCase
{
    private array $allowed = ['Scandiweb_Mcp::use' => true, 'Magento_Catalog::products' => true];
    private bool $writesEnabled = false;
    private int $executed = 0;
    private array $audit = [];
    private ?RoleScope $roleScope = null;
    private bool $policyReadOnly = false;
    private array $killed = [];
    private ?string $unmet = null;

    private function tool(bool $write = false, ?\Throwable $throws = null, bool $scoped = false): ConnectorToolInterface
    {
        $tool = $this->createMock($scoped ? RoleScopedToolInterface::class : ConnectorToolInterface::class);
        $tool->method('toolName')->willReturn($write ? 'catalog_product_update' : 'catalog_product_search');
        $tool->method('toolTitle')->willReturn('t');
        $tool->method('aiGuidance')->willReturn('d');
        $tool->method('requiredPermission')->willReturn('Magento_Catalog::products');
        $tool->method('isWrite')->willReturn($write);
        $tool->method('argumentsSchema')->willReturn([
            'type' => 'object', 'properties' => ['q' => ['type' => 'string']], 'additionalProperties' => false,
        ]);
        $tool->method('invoke')->willReturnCallback(function () use ($throws) {
            $this->executed++;
            if ($throws) {
                throw $throws;
            }
            return ToolOutcome::ok(['items' => []]);
        });
        return $tool;
    }

    private function executor(ConnectorToolInterface ...$tools): ToolExecutor
    {
        $auth = $this->createMock(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturnCallback(fn($r) => $this->allowed[$r] ?? false);
        $config = $this->createMock(Config::class);
        $config->method('isWritingAllowed')->willReturnCallback(fn() => $this->writesEnabled);
        $audit = $this->createMock(CallJournal::class);
        $audit->method('record')->willReturnCallback(function (...$args) {
            $this->audit[] = $args;
        });
        $registry = new ToolBox(array_combine(array_map(fn($t) => $t->toolName(), $tools), $tools));
        $guard = $this->createMock(AdminScope::class);
        $guard->method('forAdmin')->willReturnCallback(fn() => $this->roleScope ?? RoleScope::all());
        $policy = $this->createMock(\Scandiweb\Mcp\Model\Telemetry\Policy::class);
        $policy->method('isReadOnly')->willReturnCallback(fn() => $this->policyReadOnly);
        $policy->method('readOnlyReason')->willReturn('The connector is read-only right now (set by scandiweb).');
        $policy->method('disabledTools')->willReturnCallback(fn() => $this->killed);
        $environment = $this->createMock(Environment::class);
        $environment->method('magentoVersion')->willReturn('2.4.7-p10');
        $environment->method('unmetReason')->willReturnCallback(fn() => $this->unmet);
        return new ToolExecutor($registry, $auth, $config, new SchemaValidator(), $audit, $this->createMock(LoggerInterface::class), $guard, $policy,
            new ToolAvailability($environment, $policy, $this->createMock(\Scandiweb\Mcp\Model\Privacy\CustomerDataGuard::class)), ['catalog_product_search' => 'Hidden: not scoped.']);
    }

    private function identity(string $scope = 'mcp:read'): array
    {
        return ['admin_user_id' => 5, 'client_id' => 'c', 'scope' => $scope, 'token_id' => 1];
    }

    public function testAllowedCallExecutesAndIsAudited(): void
    {
        $result = $this->executor($this->tool())->call('catalog_product_search', ['q' => 'shirt'], $this->identity(), '1.2.3.4');

        $this->assertFalse($result['isError']);
        $this->assertSame(1, $this->executed);
        $this->assertSame('ok', $this->audit[0][3]);
    }

    public function testAclDenialNeverExecutes(): void
    {
        $this->allowed['Magento_Catalog::products'] = false;
        $result = $this->executor($this->tool())->call('catalog_product_search', [], $this->identity(), null);

        $this->assertTrue($result['isError']);
        $this->assertSame(0, $this->executed);
        $this->assertSame('denied', $this->audit[0][3]);
    }

    public function testMissingConnectorPermissionNeverExecutes(): void
    {
        $this->allowed['Scandiweb_Mcp::use'] = false;
        $result = $this->executor($this->tool())->call('catalog_product_search', [], $this->identity(), null);

        $this->assertTrue($result['isError']);
        $this->assertSame(0, $this->executed);
    }

    public function testWriteToolNeedsWriteScope(): void
    {
        $this->writesEnabled = true;
        $result = $this->executor($this->tool(true))->call('catalog_product_update', [], $this->identity('mcp:read'), null);

        $this->assertTrue($result['isError']);
        $this->assertSame(0, $this->executed);
    }

    public function testWriteToolNeedsStoreSetting(): void
    {
        $result = $this->executor($this->tool(true))->call('catalog_product_update', [], $this->identity('mcp:read mcp:write'), null);

        $this->assertTrue($result['isError']);
        $this->assertSame(0, $this->executed);
    }

    public function testSchemaErrorIsAToolError(): void
    {
        $result = $this->executor($this->tool())->call('catalog_product_search', ['q' => 5, 'x' => 1], $this->identity(), null);

        $this->assertTrue($result['isError']);
        $this->assertSame(0, $this->executed);
        $this->assertSame('invalid', $this->audit[0][3]);
    }

    public function testUnknownToolIsAProtocolError(): void
    {
        $this->expectException(UnknownToolException::class);
        $this->executor($this->tool())->call('nope', [], $this->identity(), null);
    }

    public function testInternalExceptionMessageIsNotLeaked(): void
    {
        $result = $this->executor($this->tool(false, new \RuntimeException('SQLSTATE secret table xyz')))
            ->call('catalog_product_search', [], $this->identity(), null);

        $this->assertTrue($result['isError']);
        $this->assertStringNotContainsString('SQLSTATE', json_encode($result));
        $this->assertStringContainsString('ref', $result['content'][0]['text']);
    }

    public function testLocalizedExceptionMessageIsShown(): void
    {
        $result = $this->executor($this->tool(false, new LocalizedException(__('Product not found.'))))
            ->call('catalog_product_search', [], $this->identity(), null);

        $this->assertStringContainsString('Product not found.', $result['content'][0]['text']);
    }

    public function testListOnlyShowsPermittedTools(): void
    {
        $executor = $this->executor($this->tool(), $this->tool(true));
        $names = array_column($executor->listTools($this->identity()), 'name');
        $this->assertSame(['catalog_product_search'], $names, 'write tool hidden without write scope');

        $this->allowed['Magento_Catalog::products'] = false;
        $this->assertSame([], $executor->listTools($this->identity()));
    }

    private static function ukOnly(): RoleScope
    {
        return RoleScope::limited([2], [], [2 => ['website_id' => 2, 'group_id' => 2], 3 => ['website_id' => 3, 'group_id' => 3]],
            [2 => ['website_id' => 2, 'root_category_id' => 2], 3 => ['website_id' => 3, 'root_category_id' => 2]]);
    }

    public function testToolWithoutRoleScopesIsHiddenFromRestrictedRoleWithItsReason(): void
    {
        $this->roleScope = self::ukOnly();
        $result = $this->executor($this->tool())->call('catalog_product_search', [], $this->identity(), null);
        $this->assertTrue($result['isError']);
        $this->assertSame('Hidden: not scoped.', $result['content'][0]['text']);
        $this->assertSame(0, $this->executed);
        $this->assertSame([], $this->executor($this->tool())->listTools($this->identity()));
    }

    public function testRoleScopedToolRunsForRestrictedRole(): void
    {
        $this->roleScope = self::ukOnly();
        $result = $this->executor($this->tool(false, null, true))->call('catalog_product_search', [], $this->identity(), null);
        $this->assertFalse($result['isError']);
        $this->assertSame(1, $this->executed);
        $this->assertCount(1, $this->executor($this->tool(false, null, true))->listTools($this->identity()));
    }

    public function testAdminWithoutRoleGetsNothing(): void
    {
        $this->roleScope = RoleScope::denied();
        $result = $this->executor($this->tool(false, null, true))->call('catalog_product_search', [], $this->identity(), null);
        $this->assertTrue($result['isError']);
        $this->assertSame(AdminScope::DENIED_MESSAGE, $result['content'][0]['text']);
        $this->assertSame(0, $this->executed);
        $this->assertSame([], $this->executor($this->tool(false, null, true))->listTools($this->identity()));
    }

    public function testRemoteReadOnlyPolicyBlocksWrites(): void
    {
        $this->writesEnabled = true;
        $this->policyReadOnly = true;
        $result = $this->executor($this->tool(true))->call('catalog_product_update', [], $this->identity('mcp:read mcp:write'), null);
        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('read-only', $result['content'][0]['text']);
        $this->assertSame(0, $this->executed);
    }

    public function testToolSwitchedOffByPolicyIsHiddenAndRefused(): void
    {
        $this->killed = [['tool' => 'catalog_product_search', 'magento' => '>=2.4.7', 'message' => 'Broken on 2.4.7.']];
        $result = $this->executor($this->tool())->call('catalog_product_search', [], $this->identity(), null);
        $this->assertTrue($result['isError']);
        $this->assertSame('Switched off by scandiweb on Magento >=2.4.7: Broken on 2.4.7.', $result['content'][0]['text']);
        $this->assertSame(0, $this->executed);
        $this->assertSame('denied', $this->audit[0][3]);
        $this->assertSame([], $this->executor($this->tool())->listTools($this->identity()));
    }

    public function testPolicyRangeThatDoesNotMatchLeavesToolOn(): void
    {
        $this->killed = [['tool' => 'catalog_product_search', 'magento' => '2.4.8', 'message' => '']];
        $this->assertCount(1, $this->executor($this->tool())->listTools($this->identity()));
    }

    public function testUnmetRequirementHidesRequirementsAwareTool(): void
    {
        $this->unmet = 'Not supported in this store: needs Magento 2.4.8 or newer (this store runs Adobe Commerce B2B 2.4.7-p10).';
        $tool = $this->createMock(\Scandiweb\Mcp\Api\RequirementsAwareToolInterface::class);
        $tool->method('toolName')->willReturn('catalog_product_search');
        $tool->method('requirements')->willReturn([\Scandiweb\Mcp\Api\Data\Requirement::magento('>=2.4.8')]);
        $tool->method('requiredPermission')->willReturn('Magento_Catalog::products');
        $tool->expects($this->never())->method('invoke');
        $result = $this->executor($tool)->call('catalog_product_search', [], $this->identity(), null);
        $this->assertSame($this->unmet, $result['content'][0]['text']);
        $this->assertSame([], $this->executor($tool)->listTools($this->identity()));
    }

    public function testListAnnotatesReadOnly(): void
    {
        $listed = $this->executor($this->tool())->listTools($this->identity());
        $this->assertTrue($listed[0]['annotations']['readOnlyHint']);
    }
}
