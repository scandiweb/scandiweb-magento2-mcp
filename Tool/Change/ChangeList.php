<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Change;

use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Change\ChangeRepository;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;

class ChangeList implements RoleScopedToolInterface
{
    private const PAGE_SIZE = 50;

    public function __construct(
        private readonly ChangeRepository $repository,
        private readonly ChangeService $changes,
        private readonly McpTokenUserContext $userContext
    ) {
    }

    public function toolName(): string
    {
        return 'change_list';
    }

    public function toolTitle(): string
    {
        return 'My proposed changes';
    }

    public function aiGuidance(): string
    {
        return 'Changes proposed through this connection by the current admin, newest first, 50 per page (next_page when there are more), with status (pending, applied, rejected, failed, reverted, expired) and diff.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'status' => ['type' => 'string', 'enum' => ['pending', 'applied', 'rejected', 'failed', 'reverted', 'expired']],
                'change_id' => ['type' => 'string', 'maxLength' => 32, 'description' => 'One change only.'],
                'page' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Page of 50, newest first (default 1).'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Scandiweb_Mcp::use';
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $adminId = (int)$this->userContext->getIdentity()['admin_user_id'];
        if (!empty($arguments['change_id'])) {
            $change = $this->repository->get($arguments['change_id']);
            if ($change === null || $change['admin_user_id'] !== $adminId) {
                return ToolOutcome::fail('No such change for this admin.');
            }
            return ToolOutcome::ok($this->changes->present($change));
        }
        $page = (int)($arguments['page'] ?? 1);
        $status = $arguments['status'] ?? null;
        $total = $this->repository->count($status, $adminId);
        $items = array_map(
            fn($c) => $this->changes->present($c),
            $this->repository->getList($status, $adminId, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE)
        );
        $result = ['items' => $items, 'count' => count($items), 'total' => $total, 'page' => $page];
        if ($page * self::PAGE_SIZE < $total) {
            $result['next_page'] = $page + 1;
        }
        return ToolOutcome::ok($result);
    }
}
