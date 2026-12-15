<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Health;

use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\ConnectorToolInterface;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\Target\IndexerTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Health\StoreHealth;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Promo\CartRuleCreate;

class ReindexRequest implements ConnectorToolInterface
{
    public function __construct(
        private readonly IndexerTarget $target,
        private readonly StoreHealth $health,
        private readonly ChangeService $changes,
        private readonly McpTokenUserContext $userContext,
        private readonly Config $config
    ) {
    }

    public function toolName(): string
    {
        return 'health_reindex';
    }

    public function toolTitle(): string
    {
        return 'Propose a reindex';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a reindex. Default mode "invalidate": marks the indexers "Reindex required" and cron (indexer_reindex_all_invalid) rebuilds them '
            . 'in the background, because a full reindex can take minutes to hours and must not run in a web request. '
            . 'Mode "reindex_now" runs at approval and is allowed only for tiny indexers (' . implode(', ', IndexerTarget::INLINE) . '). '
            . 'Nothing runs until a human approves. Cannot be undone.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'indexers' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => ['type' => 'string', 'enum' => $this->health->indexerIds()]],
                'mode' => ['type' => 'string', 'enum' => IndexerTarget::MODES, 'description' => 'Default invalidate.'],
                'reason' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why, in one sentence. Shown to the approving admin.'],
            ],
            'required' => ['indexers'],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return StoreHealth::INVALIDATE_ACL;
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $mode = (string)($arguments['mode'] ?? 'invalidate');
        $cronRecent = null;
        if ($mode === 'invalidate') {
            try {
                $cronRecent = $this->health->cron()['ran_in_last_15_min'];
            } catch (\Throwable) {
                $cronRecent = null;
            }
        }
        $prepared = $this->target->prepare((array)$arguments['indexers'], $mode, $cronRecent);
        $change = $this->changes->proposeAction(
            (array)$this->userContext->getIdentity(),
            $this->toolName(),
            IndexerTarget::TYPE,
            $prepared['ref'],
            $prepared['label'],
            $prepared['payload'],
            $arguments['reason'] ?? null
        );
        return ToolOutcome::ok([
            'applied' => false,
            'what_happens' => $prepared['payload']['what_happens'],
            'undo' => 'Cannot be undone once approved.',
            'next_step' => CartRuleCreate::nextStep($this->config),
        ] + $change);
    }
}
