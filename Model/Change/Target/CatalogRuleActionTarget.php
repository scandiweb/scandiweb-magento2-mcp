<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;
use Scandiweb\Mcp\Model\Promo\Promo;

/**
 * Creates a catalog price rule (like Add New Rule, then Save and Apply) or deletes one. Conditions: products by SKU
 * and/or category. Revert deletes the created rule while it is unchanged, or creates a deleted rule again (new id).
 */
class CatalogRuleActionTarget implements PreparingTargetInterface, RevertibleActionTargetInterface
{
    public const TYPE = 'catalog_rule_action';
    public const ACTIONS = ['by_percent' => 'percent off the price', 'by_fixed' => 'fixed amount off the price',
        'to_percent' => 'price becomes this percent of the original', 'to_fixed' => 'price becomes this fixed amount'];
    private const COMBINE = 'Magento\CatalogRule\Model\Rule\Condition\Combine';
    private const PRODUCT = 'Magento\CatalogRule\Model\Rule\Condition\Product';
    private const KEEP = ['name', 'description', 'is_active', 'website_ids', 'customer_group_ids', 'from_date', 'to_date', 'simple_action',
        'discount_amount', 'sort_order', 'stop_rules_processing', 'conditions_serialized'];

    public function __construct(private readonly Promo $promo)
    {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return Promo::CATALOG_ACL;
    }

    public function getFields(): array
    {
        return ['action' => 'text', 'params' => 'text', 'what_happens' => 'text'];
    }

    public function load(string $ref, ?int $storeId): array
    {
        return ['label' => $ref, 'values' => []];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $this->execute($values);
    }

    public function requiredPermissionsFor(array $payload): array
    {
        return [Promo::CATALOG_ACL];
    }

    public function isRevertible(array $payload): bool
    {
        return true;
    }

    public function getRevertAclResourcesFor(array $payload): array
    {
        return [Promo::CATALOG_ACL];
    }

    public function prepare(array $in): array
    {
        return ($in['action'] ?? '') === 'delete' ? $this->prepareDelete((int)($in['rule_id'] ?? 0)) : $this->prepareCreate($in);
    }

    private function prepareCreate(array $in): array
    {
        if ($this->promo->catalogStaging()) {
            throw new LocalizedException(__('This store schedules catalog price rules with Content Staging; create the rule in the admin.'));
        }
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') {
            throw new LocalizedException(__('name is required.'));
        }
        $action = (string)($in['simple_action'] ?? 'by_percent');
        if (!isset(self::ACTIONS[$action])) {
            throw new LocalizedException(__('simple_action must be one of %1.', implode(', ', array_keys(self::ACTIONS))));
        }
        $amount = (float)($in['discount_amount'] ?? 0);
        if ($amount <= 0 || (in_array($action, ['by_percent', 'to_percent'], true) && $amount > 100)) {
            throw new LocalizedException(__('discount_amount must be more than 0 (and at most 100 for a percentage).'));
        }
        foreach (['from_date', 'to_date'] as $d) {
            if (!empty($in[$d]) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$in[$d])) {
                throw new LocalizedException(__('%1 must be YYYY-MM-DD.', $d));
            }
        }
        if (!empty($in['from_date']) && !empty($in['to_date']) && $in['to_date'] < $in['from_date']) {
            throw new LocalizedException(__('to_date is before from_date.'));
        }
        $websites = $this->promo->resolveWebsites((array)($in['websites'] ?? []));
        $groups = $this->promo->resolveGroups((array)($in['customer_groups'] ?? []));
        $skus = array_values(array_unique(array_filter(array_map('trim', array_map('strval', (array)($in['skus'] ?? []))), 'strlen')));
        $categories = array_values(array_unique(array_map('intval', (array)($in['category_ids'] ?? []))));
        $params = [
            'name' => mb_substr($name, 0, 255),
            'description' => isset($in['description']) ? (string)$in['description'] : null,
            'is_active' => (bool)($in['is_active'] ?? true),
            'website_ids' => $websites,
            'customer_group_ids' => $groups,
            'from_date' => $in['from_date'] ?? null,
            'to_date' => $in['to_date'] ?? null,
            'simple_action' => $action,
            'discount_amount' => $amount,
            'sort_order' => (int)($in['priority'] ?? 0),
            'stop_rules_processing' => (bool)($in['stop_further_rules'] ?? false),
            'skus' => $skus,
            'category_ids' => $categories,
        ];
        $lines = [
            sprintf('Creates catalog price rule "%s": %s %s, %s, websites %s, customer groups %s.', $params['name'], $this->amount($action, $amount), self::ACTIONS[$action],
                $params['is_active'] ? 'active' : 'inactive', implode(', ', $this->promo->websiteNames($websites)), implode(', ', $this->promo->groupNames($groups))),
            $skus || $categories
                ? sprintf('Applies to products %s%s%s.', $skus ? 'with SKU ' . implode(', ', array_slice($skus, 0, 20)) . (count($skus) > 20 ? ' …' : '') : '',
                    $skus && $categories ? ' or ' : '', $categories ? 'in categories ' . implode(', ', $categories) : '')
                : 'No conditions: it applies to EVERY product on these websites.',
            ($params['from_date'] || $params['to_date']) ? sprintf('Dates: %s to %s.', $params['from_date'] ?? 'now', $params['to_date'] ?? 'open end') : 'No end date.',
            'Saved and applied like "Save and Apply"; storefront prices change once the catalog rule index is rebuilt (next cron run).',
        ];
        $warnings = !$skus && !$categories && $params['is_active']
            ? ['No conditions: every product of these websites and customer groups gets this price as soon as the index is rebuilt.'] : [];
        return [
            'ref' => mb_substr($params['name'], 0, 200),
            'label' => sprintf('New catalog price rule "%s"', mb_substr($params['name'], 0, 200)),
            'payload' => ['action' => 'create', 'params' => $params, 'what_happens' => $lines, 'warnings' => $warnings,
                'undo' => 'deletes the rule again while it is unchanged'],
            'warnings' => $warnings,
        ];
    }

    private function prepareDelete(int $id): array
    {
        $rule = $this->promo->catalogRule($id);
        $snapshot = $this->snapshot($rule);
        $warnings = $rule->getIsActive() ? ['The rule is active: the prices it gives return to normal after the catalog rule index is rebuilt.'] : [];
        return [
            'ref' => (string)$id,
            'label' => sprintf('Delete catalog price rule #%d "%s"', $id, $rule->getName()),
            'payload' => [
                'action' => 'delete',
                'params' => ['rule_id' => $id, 'snapshot' => $snapshot],
                'what_happens' => [sprintf('Deletes catalog price rule #%d "%s" and applies the rules again like "Save and Apply".', $id, $rule->getName())],
                'warnings' => $warnings,
                'undo' => 'creates the same rule again (with a new id)',
            ],
            'warnings' => $warnings,
        ];
    }

    public function execute(array $payload): mixed
    {
        $p = (array)$payload['params'];
        if ($payload['action'] === 'delete') {
            $rule = $this->promo->catalogRule((int)$p['rule_id']);
            if ($this->snapshot($rule) != (array)$p['snapshot']) {
                throw new LocalizedException(__('Catalog price rule #%1 was changed after the delete was proposed; nothing was deleted.', $p['rule_id']));
            }
            $this->promo->catalogRepository()->deleteById((int)$p['rule_id']);
            return ['deleted' => (int)$p['rule_id'], 'note' => $this->promo->applyCatalogRules()];
        }
        $rule = $this->promo->createObject(\Magento\CatalogRule\Model\Rule::class);
        $rule->loadPost(['conditions' => $this->conditions((array)$p['skus'], (array)$p['category_ids'])]);
        foreach (['name', 'description', 'from_date', 'to_date', 'simple_action', 'discount_amount', 'sort_order'] as $key) {
            $rule->setData($key, $p[$key]);
        }
        $rule->setIsActive($p['is_active'] ? 1 : 0)->setStopRulesProcessing($p['stop_rules_processing'] ? 1 : 0)
            ->setWebsiteIds($p['website_ids'])->setCustomerGroupIds($p['customer_group_ids']);
        $saved = $this->promo->catalogRepository()->save($rule);
        $id = (int)$saved->getRuleId();
        return ['rule_id' => $id, 'snapshot' => $this->snapshot($this->promo->catalogRule($id)), 'note' => $this->promo->applyCatalogRules()];
    }

    public function revertAction(array $payload, mixed $result = null): mixed
    {
        if ($payload['action'] === 'delete') {
            $s = (array)$payload['params']['snapshot'];
            $rule = $this->promo->createObject(\Magento\CatalogRule\Model\Rule::class);
            foreach ($s as $key => $value) {
                $rule->setData($key, in_array($key, ['website_ids', 'customer_group_ids'], true) ? (array)json_decode((string)$value, true) : $value);
            }
            $id = (int)$this->promo->catalogRepository()->save($rule)->getRuleId();
            return ['note' => sprintf('Catalog price rule created again as #%d. %s', $id, $this->promo->applyCatalogRules())];
        }
        $id = (int)($result['rule_id'] ?? 0);
        try {
            $rule = $this->promo->catalogRule($id);
        } catch (LocalizedException) {
            return ['note' => sprintf('Catalog price rule #%d was already deleted.', $id)];
        }
        if ($this->snapshot($rule) != (array)($result['snapshot'] ?? [])) {
            throw new LocalizedException(__('Catalog price rule #%1 was changed after it was created; it is kept.', $id));
        }
        $this->promo->catalogRepository()->deleteById($id);
        return ['note' => sprintf('Catalog price rule #%d deleted. %s', $id, $this->promo->applyCatalogRules())];
    }

    /** Admin-form shaped conditions for Rule::loadPost(): any of the SKUs or categories. */
    private function conditions(array $skus, array $categories): array
    {
        $tree = ['1' => ['type' => self::COMBINE, 'aggregator' => 'any', 'value' => '1', 'new_child' => '']];
        $n = 0;
        if ($skus) {
            $tree['1--' . ++$n] = ['type' => self::PRODUCT, 'attribute' => 'sku', 'operator' => '()', 'value' => implode(', ', $skus)];
        }
        if ($categories) {
            $tree['1--' . ++$n] = ['type' => self::PRODUCT, 'attribute' => 'category_ids', 'operator' => '()', 'value' => implode(', ', $categories)];
        }
        if (!$n) {
            $tree['1']['aggregator'] = 'all';
        }
        return $tree;
    }

    private function snapshot(object $rule): array
    {
        $snap = [];
        foreach (self::KEEP as $key) {
            $value = $rule->getData($key);
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d');
            }
            $snap[$key] = is_array($value) ? (string)json_encode(array_values(array_map('intval', $value))) : ($value === null ? null : (string)$value);
        }
        return $snap;
    }

    private function amount(string $action, float $amount): string
    {
        return in_array($action, ['by_percent', 'to_percent'], true) ? rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.') . '%' : number_format($amount, 2, '.', '');
    }
}
