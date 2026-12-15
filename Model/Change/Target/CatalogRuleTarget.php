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
use Scandiweb\Mcp\Model\Change\CheckingTargetInterface;
use Scandiweb\Mcp\Model\Change\NotingTargetInterface;
use Scandiweb\Mcp\Model\Change\ValidatingTargetInterface;
use Scandiweb\Mcp\Model\Promo\Promo;

/**
 * Simple fields of one catalog price rule (ref = rule id), saved through CatalogRuleRepositoryInterface and then
 * applied like the admin "Save and Apply" (prices change once the catalog rule index is rebuilt).
 */
class CatalogRuleTarget implements ValidatingTargetInterface, CheckingTargetInterface, NotingTargetInterface
{
    public const TYPE = 'catalog_rule';

    private array $context = [];
    private ?string $note = null;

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
        $fields = [
            'is_active' => 'bool',
            'name' => 'string',
            'description' => 'text',
            'from_date' => 'date',
            'to_date' => 'date',
            'discount_amount' => 'number',
            'sort_order' => 'number',
            'stop_rules_processing' => 'bool',
        ];
        if ($this->promo->catalogStaging()) {
            unset($fields['from_date'], $fields['to_date']);
        }
        return $fields;
    }

    public function validateValue(string $field, mixed $value): mixed
    {
        if ($field === 'discount_amount' || $field === 'sort_order') {
            if (!is_numeric($value) || (float)$value < 0) {
                throw new LocalizedException(__('%1 must be a number >= 0.', $field));
            }
            if ($field === 'sort_order' && (float)$value != (int)$value) {
                throw new LocalizedException(__('sort_order must be a whole number.'));
            }
        }
        if ($field === 'name' && is_string($value) && mb_strlen($value) > 255) {
            throw new LocalizedException(__('name is longer than 255 characters.'));
        }
        return $value;
    }

    public function check(array $resulting, array $changed): array
    {
        $action = (string)($this->context['simple_action'] ?? '');
        if (in_array($action, ['by_percent', 'to_percent'], true) && ($resulting['discount_amount'] ?? 0) > 100) {
            throw new LocalizedException(__('A percentage cannot be more than 100.'));
        }
        $from = $resulting['from_date'] ?? null;
        $to = $resulting['to_date'] ?? null;
        if ($from && $to && $to < $from) {
            throw new LocalizedException(__('to_date (%1) is before from_date (%2).', $to, $from));
        }
        $warnings = [];
        if (!empty($resulting['is_active']) && isset($changed['is_active']) && ($this->context['conditions'] ?? 0) === 0) {
            $warnings[] = sprintf('No conditions: once on, the discount applies to every product on websites %s for customer groups %s.',
                implode(', ', $this->context['websites'] ?? []), implode(', ', $this->context['groups'] ?? []));
        }
        $warnings[] = 'After approval the rule is saved and applied like the admin "Save and Apply"; storefront prices change once the catalog rule index is rebuilt (next cron run).';
        return $warnings;
    }

    public function load(string $ref, ?int $storeId): array
    {
        $rule = $this->promo->catalogRule($this->id($ref));
        $values = [];
        foreach ($this->getFields() as $field => $kind) {
            $value = $rule->getData($field);
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d');
            }
            $values[$field] = match (true) {
                $value === null || $value === '' => null,
                $kind === 'bool' => (bool)$value,
                $kind === 'number' => (float)$value,
                $kind === 'date' => substr((string)$value, 0, 10),
                default => (string)$value,
            };
        }
        try {
            $conditions = \Scandiweb\Mcp\Model\Promo\ConditionText::count($rule->getConditions()->asArray());
        } catch (\Throwable) {
            $conditions = null;
        }
        $this->context = [
            'simple_action' => $rule->getSimpleAction(),
            'conditions' => $conditions,
            'websites' => $this->promo->websiteNames((array)$rule->getWebsiteIds()),
            'groups' => $this->promo->groupNames((array)$rule->getCustomerGroupIds()),
        ];
        return ['label' => sprintf('Catalog price rule #%d "%s"', $rule->getRuleId(), $rule->getName()), 'values' => $values];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $this->note = null;
        $rule = $this->promo->catalogRule($this->id($ref));
        foreach ($values as $field => $value) {
            $rule->setData($field, match (true) {
                $value === null => null,
                is_bool($value) => $value ? 1 : 0,
                $field === 'sort_order' => (int)$value,
                default => $value,
            });
        }
        $this->promo->catalogRepository()->save($rule);
        $this->note = $this->promo->applyCatalogRules();
    }

    public function lastNote(): ?string
    {
        return $this->note;
    }

    private function id(string $ref): int
    {
        if (!ctype_digit($ref) || (int)$ref < 1) {
            throw new LocalizedException(__('A catalog price rule id is a positive number, got "%1".', $ref));
        }
        return (int)$ref;
    }
}
