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
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;

/**
 * Proposes a change. Never writes: the result is a pending change with a diff and a review link.
 */
abstract class AbstractProposeTool implements ConnectorToolInterface
{
    public function __construct(
        protected readonly ChangeService $changes,
        protected readonly TargetPool $targets,
        protected readonly McpTokenUserContext $userContext,
        protected readonly Config $config
    ) {
    }

    abstract protected function targetType(): string;

    abstract protected function refSchema(): array;

    abstract protected function ref(array $arguments): string;

    /** Reference arguments that must be present (store_id, for example, is optional). */
    protected function requiredRefs(): array
    {
        return array_keys($this->refSchema());
    }

    protected function storeId(array $arguments): ?int
    {
        return isset($arguments['store_id']) ? (int)$arguments['store_id'] : null;
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function requiredPermission(): string
    {
        return $this->targets->get($this->targetType())->requiredPermission();
    }

    /**
     * JSON Schema properties for a target's fields.
     */
    public static function fieldProperties(array $fields): array
    {
        $properties = [];
        foreach ($fields as $field => $kind) {
            $properties[$field] = match ($kind) {
                'price' => ['type' => ['number', 'null'], 'minimum' => 0, 'description' => 'null removes the value (e.g. a special price)'],
                'visibility' => ['type' => 'string', 'enum' => ['not_visible', 'catalog', 'search', 'catalog_search']],
                'bool' => ['type' => 'boolean'],
                'number' => ['type' => 'number'],
                'option' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Dropdown: option label or option id'],
                'date' => ['type' => ['string', 'null'], 'maxLength' => 10, 'format' => 'date', 'description' => 'YYYY-MM-DD; null removes it'],
                'html' => ['type' => 'string', 'maxLength' => 65000, 'description' => 'HTML'],
                default => ['type' => 'string', 'maxLength' => 65000],
            };
        }
        return $properties;
    }

    public function argumentsSchema(): array
    {
        $properties = self::fieldProperties($this->targets->get($this->targetType())->getFields());
        return [
            'type' => 'object',
            'properties' => $this->refSchema() + [
                'changes' => ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false,
                    'description' => 'Only the fields to change, with their new values.'],
                'reason' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why, in one sentence. Shown to the approving admin.'],
            ],
            'required' => array_merge($this->requiredRefs(), ['changes']),
            'additionalProperties' => false,
        ];
    }

    public function invoke(array $arguments): ToolOutcome
    {
        if (!$arguments['changes']) {
            return ToolOutcome::fail('No changes given.');
        }
        $change = $this->changes->propose(
            (array)$this->userContext->getIdentity(),
            $this->toolName(),
            $this->targetType(),
            $this->ref($arguments),
            $this->storeId($arguments),
            $arguments['changes'],
            $arguments['reason'] ?? null
        );
        $how = $this->config->isChatApprovalEnabled()
            ? 'Show the user the diff. If the user explicitly confirms, call change_apply with this change_id; or the user can open review_url and approve in Magento admin.'
            : 'Show the user the diff and the review_url. An admin must open it and click Approve in Magento admin; you cannot apply it yourself.';
        return ToolOutcome::ok(['applied' => false, 'next_step' => $how] + $change);
    }
}
