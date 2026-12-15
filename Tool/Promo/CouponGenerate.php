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
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RequirementsAwareToolInterface;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\Target\CouponGenerateTarget;
use Scandiweb\Mcp\Model\Compat\Environment;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Promo\Promo;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;

class CouponGenerate implements RoleScopedToolInterface, RequirementsAwareToolInterface
{
    public function __construct(
        private readonly CouponGenerateTarget $target,
        private readonly ChangeService $changes,
        private readonly McpTokenUserContext $userContext,
        private readonly Config $config
    ) {
    }

    public function toolName(): string
    {
        return 'promo_coupon_generate';
    }

    public function toolTitle(): string
    {
        return 'Propose generating coupon codes';
    }

    public function aiGuidance(): string
    {
        return 'Proposes generating N unique coupon codes (max ' . CouponGenerateTarget::MAX_QTY . ') for a cart price rule with coupon type "auto". '
            . 'Usage limits come from the rule. Nothing is generated until a human approves; the result lists the codes. '
            . 'Revert deletes exactly those codes while none has been used.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'rule_id' => ['type' => 'integer', 'minimum' => 1],
                'quantity' => ['type' => 'integer', 'minimum' => 1, 'maximum' => CouponGenerateTarget::MAX_QTY],
                'length' => ['type' => 'integer', 'minimum' => 4, 'maximum' => 32, 'description' => 'Characters, without prefix/suffix/dashes. Default 12.'],
                'format' => ['type' => 'string', 'enum' => ['alphanum', 'alpha', 'num'], 'description' => 'Default alphanum.'],
                'prefix' => ['type' => 'string', 'maxLength' => 50],
                'suffix' => ['type' => 'string', 'maxLength' => 50],
                'dash_every' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 32, 'description' => 'Insert a dash every N characters; 0 = none.'],
                'reason' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why, in one sentence. Shown to the approving admin.'],
            ],
            'required' => ['rule_id', 'quantity'],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return Promo::CART_ACL;
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function requirements(): array
    {
        return [Requirement::feature(Environment::CART_RULES)];
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $prepared = $this->target->prepare($arguments);
        $change = $this->changes->proposeAction(
            (array)$this->userContext->getIdentity(),
            $this->toolName(),
            CouponGenerateTarget::TYPE,
            $prepared['ref'],
            $prepared['label'],
            $prepared['payload'],
            $arguments['reason'] ?? null
        );
        return ToolOutcome::ok([
            'applied' => false,
            'what_happens' => $prepared['payload']['what_happens'],
            'undo' => 'Can be reverted from the review page: Revert ' . $prepared['payload']['undo'] . '.',
            'next_step' => CartRuleCreate::nextStep($this->config),
        ] + $change);
    }
}
