<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Promo;

use Scandiweb\Mcp\Api\OptionalToolInterface;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\Target\CatalogRuleActionTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Promo\Promo;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractActionProposeTool;

/**
 * promo_catalog_rule_create or promo_catalog_rule_delete (set in di.xml).
 */
class CatalogRuleAction extends AbstractActionProposeTool implements OptionalToolInterface
{
    public function __construct(
        ChangeService $changes,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly CatalogRuleActionTarget $target,
        private readonly Promo $promo,
        private readonly string $action = 'create'
    ) {
        parent::__construct($changes, $userContext, $config);
    }

    protected function target(): PreparingTargetInterface
    {
        return $this->target;
    }

    protected function input(array $arguments): array
    {
        return parent::input($arguments) + ['action' => $this->action];
    }

    public function isOffered(): bool
    {
        return $this->promo->hasCatalogRules();
    }

    public function notOfferedReason(): string
    {
        return $this->promo->catalogUnavailableReason();
    }

    public function toolName(): string
    {
        return 'promo_catalog_rule_' . $this->action;
    }

    public function toolTitle(): string
    {
        return $this->action === 'create' ? 'Propose a new catalog price rule' : 'Propose deleting a catalog price rule';
    }

    public function aiGuidance(): string
    {
        return $this->action === 'create'
            ? 'Proposes a new catalog price rule (Marketing → Catalog Price Rules → Add New Rule, then Save and Apply): name, websites, customer groups, '
                . 'simple_action (by_percent, by_fixed, to_percent, to_fixed), discount_amount, optional dates, priority, stop further rules, and the '
                . 'products it applies to: skus and/or category_ids (any of them). Without skus and category_ids it applies to every product. Nothing '
                . 'happens until a human approves; Revert deletes it again while it is unchanged. Edit it later with promo_catalog_rule_update.'
            : 'Proposes deleting one catalog price rule (rule_id from promo_catalog_rule_search); the rules are applied again afterwards. Nothing '
                . 'happens until a human approves; Revert creates it again.';
    }

    public function argumentsSchema(): array
    {
        $properties = $this->action === 'create'
            ? [
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'description' => ['type' => 'string', 'maxLength' => 2000],
                'websites' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => ['string', 'integer']], 'description' => 'Website codes or ids, or ["all"]'],
                'customer_groups' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => ['string', 'integer']], 'description' => 'Group names or ids, or ["all"]'],
                'simple_action' => ['type' => 'string', 'enum' => array_keys(CatalogRuleActionTarget::ACTIONS)],
                'discount_amount' => ['type' => 'number', 'exclusiveMinimum' => 0],
                'from_date' => ['type' => 'string', 'format' => 'date'],
                'to_date' => ['type' => 'string', 'format' => 'date'],
                'priority' => ['type' => 'integer', 'minimum' => 0],
                'stop_further_rules' => ['type' => 'boolean'],
                'is_active' => ['type' => 'boolean', 'default' => true],
                'skus' => ['type' => 'array', 'maxItems' => 500, 'items' => ['type' => 'string']],
                'category_ids' => ['type' => 'array', 'maxItems' => 200, 'items' => ['type' => 'integer', 'minimum' => 1]],
            ]
            : ['rule_id' => ['type' => 'integer', 'minimum' => 1]];
        return [
            'type' => 'object',
            'properties' => $properties + ['reason' => self::reasonProperty()],
            'required' => $this->action === 'create' ? ['name', 'websites', 'customer_groups', 'simple_action', 'discount_amount'] : ['rule_id'],
            'additionalProperties' => false,
        ];
    }
}
