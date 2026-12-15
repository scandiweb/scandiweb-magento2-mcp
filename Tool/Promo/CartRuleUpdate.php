<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Promo;

use Scandiweb\Mcp\Api\Data\Requirement;
use Scandiweb\Mcp\Api\RequirementsAwareToolInterface;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\Target\CartRuleTarget;
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Compat\Environment;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Promo\Promo;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractProposeTool;

class CartRuleUpdate extends AbstractProposeTool implements RoleScopedToolInterface, RequirementsAwareToolInterface
{
    public function __construct(
        ChangeService $changes,
        TargetPool $targets,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly Promo $promo
    ) {
        parent::__construct($changes, $targets, $userContext, $config);
    }

    public function toolName(): string
    {
        return 'promo_cart_rule_update';
    }

    public function toolTitle(): string
    {
        return 'Propose a cart price rule change';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a change to one cart price rule: switch it on or off (is_active), or edit name, description, dates, discount amount, '
            . 'max discounted qty, step, priority (sort_order), stop further rules, uses per customer / per coupon, discount on shipping. '
            . 'Read promo_cart_rule_get first. Nothing changes until a human approves; Revert puts the old values back unless someone changed '
            . 'the same fields in the meantime.'
            . ($this->promo->cartStaging() ? ' Dates are not offered here: ' . $this->promo->stagingDatesNote() : '');
    }

    protected function targetType(): string
    {
        return CartRuleTarget::TYPE;
    }

    protected function refSchema(): array
    {
        return ['rule_id' => ['type' => 'integer', 'minimum' => 1]];
    }

    protected function ref(array $arguments): string
    {
        return (string)(int)$arguments['rule_id'];
    }

    public function requirements(): array
    {
        return [Requirement::feature(Environment::CART_RULES)];
    }
}
