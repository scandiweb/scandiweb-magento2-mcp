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
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Compat\Environment;
use Scandiweb\Mcp\Model\Promo\Promo;
use Scandiweb\Mcp\Model\Promo\RulePresenter;

class CatalogRuleGet implements RoleScopedToolInterface, RequirementsAwareToolInterface
{
    public function __construct(
        private readonly Promo $promo,
        private readonly RulePresenter $presenter,
        private readonly AdminScope $adminScope
    ) {
    }

    public function toolName(): string
    {
        return 'promo_catalog_rule_get';
    }

    public function toolTitle(): string
    {
        return 'Get a catalog price rule';
    }

    public function aiGuidance(): string
    {
        return 'One catalog price rule in full: discount, dates, websites, customer groups, priority, description, the product condition tree, '
            . 'and the state of the catalog rule index.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['rule_id' => ['type' => 'integer', 'minimum' => 1]],
            'required' => ['rule_id'],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return Promo::CATALOG_ACL;
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function requirements(): array
    {
        return [Requirement::feature(Environment::CATALOG_RULES)];
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $rule = $this->promo->catalogRule((int)$arguments['rule_id']);
        if (!$this->adminScope->current()->hasAnyWebsite((array)$rule->getWebsiteIds())) {
            return ToolOutcome::fail(sprintf('No catalog price rule with id %d in the websites your admin role may access.', $arguments['rule_id']));
        }
        $out = $this->presenter->catalogRule($rule, true);
        $out['rules_need_applying'] = $this->promo->catalogRulesDirty();
        return ToolOutcome::ok($out);
    }
}
