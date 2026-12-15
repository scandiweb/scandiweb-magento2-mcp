<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Change;

use Scandiweb\Mcp\Api\OptionalToolInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Change\ChangeRepository;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;

/**
 * "APPROVE in chat". Exists only when the store enabled chat approval and the admin role has
 * Scandiweb_Mcp::approve_in_chat. Marked destructive, so MCP clients ask the human before running it.
 * Only the admin who proposed the change, through the same client, can apply it here.
 */
class ChangeApply implements RoleScopedToolInterface, OptionalToolInterface
{
    public function __construct(
        private readonly ChangeService $changes,
        private readonly ChangeRepository $repository,
        private readonly McpTokenUserContext $userContext,
        private readonly Config $config
    ) {
    }

    public function toolName(): string
    {
        return 'change_apply';
    }

    public function toolTitle(): string
    {
        return 'Apply or reject a proposed change';
    }

    public function aiGuidance(): string
    {
        return 'Applies (or rejects) a change you proposed earlier. Call it ONLY after the user explicitly confirmed this exact change in the conversation. '
            . 'The change is applied only if nobody edited the same fields since it was proposed.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'change_id' => ['type' => 'string', 'minLength' => 32, 'maxLength' => 32],
                'decision' => ['type' => 'string', 'enum' => ['approve', 'reject']],
            ],
            'required' => ['change_id', 'decision'],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Scandiweb_Mcp::approve_in_chat';
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function isOffered(): bool
    {
        return $this->config->isChatApprovalEnabled();
    }

    public function notOfferedReason(): string
    {
        return 'Approving in chat is switched off on this store; approve in Magento admin using the review link.';
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $identity = (array)$this->userContext->getIdentity();
        $change = $this->repository->get($arguments['change_id']);
        if ($change === null || $change['admin_user_id'] !== (int)$identity['admin_user_id'] || $change['client_id'] !== $identity['client_id']) {
            return ToolOutcome::fail('No such change proposed by you through this connection.');
        }
        $result = $arguments['decision'] === 'approve'
            ? $this->changes->approve($arguments['change_id'], (int)$identity['admin_user_id'], 'chat')
            : $this->changes->reject($arguments['change_id'], (int)$identity['admin_user_id'], 'chat');
        return ToolOutcome::ok($result);
    }
}
