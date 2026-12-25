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
use Scandiweb\Mcp\Api\ConnectorToolInterface;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Promo\CartRuleCreate;

/**
 * Proposes one action (create, duplicate, delete, ...). Never writes: the result is a pending change and a review link.
 */
abstract class AbstractActionProposeTool implements ConnectorToolInterface
{
    public function __construct(
        protected readonly ChangeService $changes,
        protected readonly McpTokenUserContext $userContext,
        protected readonly Config $config
    ) {
    }

    abstract protected function target(): PreparingTargetInterface;

    /** Tool input → what the target's prepare() expects. */
    protected function input(array $arguments): array
    {
        unset($arguments['reason']);
        return $arguments;
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function requiredPermission(): string
    {
        return $this->target()->requiredPermission();
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $target = $this->target();
        $prepared = $target->prepare($this->input($arguments));
        $change = $this->changes->proposeAction(
            (array)$this->userContext->getIdentity(),
            $this->toolName(),
            $target->getType(),
            $prepared['ref'],
            $prepared['label'],
            $prepared['payload'],
            $arguments['reason'] ?? null,
            $prepared['before'] ?? []
        );
        $revertible = $target instanceof RevertibleActionTargetInterface && $target->isRevertible($prepared['payload']);
        $result = [
            'applied' => false,
            'what_happens' => $prepared['payload']['what_happens'],
            'undo' => $revertible
                ? 'Can be reverted from the review page: Revert ' . ($prepared['payload']['undo'] ?? 'runs the opposite action') . '.'
                : 'Cannot be undone once approved.',
            'next_step' => CartRuleCreate::nextStep($this->config),
        ];
        if ($prepared['warnings']) {
            $result['warnings'] = $prepared['warnings'];
        }
        return ToolOutcome::ok($result + $change);
    }

    protected static function reasonProperty(): array
    {
        return ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why, in one sentence. Shown to the approving admin.'];
    }
}
