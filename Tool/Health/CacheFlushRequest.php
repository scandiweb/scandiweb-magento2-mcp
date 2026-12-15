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
use Scandiweb\Mcp\Model\Change\Target\CacheFlushTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Health\StoreHealth;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Promo\CartRuleCreate;

class CacheFlushRequest implements ConnectorToolInterface
{
    public function __construct(
        private readonly CacheFlushTarget $target,
        private readonly StoreHealth $health,
        private readonly ChangeService $changes,
        private readonly McpTokenUserContext $userContext,
        private readonly Config $config
    ) {
    }

    public function toolName(): string
    {
        return 'health_cache_flush';
    }

    public function toolTitle(): string
    {
        return 'Propose flushing cache types';
    }

    public function aiGuidance(): string
    {
        return 'Proposes cleaning the given cache types, or every invalidated one (invalidated: true), like Cache Management > Refresh. '
            . 'Nothing runs until a human approves. Cannot be undone (caches rebuild themselves).';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'types' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string', 'enum' => $this->health->cacheTypeIds()]],
                'invalidated' => ['type' => 'boolean', 'description' => 'Add every invalidated cache type.'],
                'reason' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why, in one sentence. Shown to the approving admin.'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return StoreHealth::CACHE_FLUSH_ACL;
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $prepared = $this->target->prepare((array)($arguments['types'] ?? []), !empty($arguments['invalidated']));
        $change = $this->changes->proposeAction(
            (array)$this->userContext->getIdentity(),
            $this->toolName(),
            CacheFlushTarget::TYPE,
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
