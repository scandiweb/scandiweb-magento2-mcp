<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Promo;

/**
 * Turns a rule's condition tree into one readable line. Accepts both shapes Magento uses: the service-contract
 * ConditionInterface array (condition_type, attribute_name, aggregator_type) and the model asArray()
 * (type, attribute, aggregator).
 */
class ConditionText
{
    private const OPERATORS = [
        '==' => 'is', '!=' => 'is not', '>=' => '>=', '<=' => '<=', '>' => '>', '<' => '<',
        '{}' => 'contains', '!{}' => 'does not contain', '()' => 'is one of', '!()' => 'is not one of', '<=>' => 'is undefined',
    ];
    private const ADDRESS = [
        'base_subtotal_with_discount' => 'subtotal (excl. tax)', 'base_subtotal_total_incl_tax' => 'subtotal (incl. tax)',
        'base_subtotal' => 'subtotal', 'total_qty' => 'total items quantity', 'weight' => 'total weight',
        'payment_method' => 'payment method', 'shipping_method' => 'shipping method', 'postcode' => 'shipping postcode',
        'region' => 'shipping region', 'region_id' => 'shipping state/province', 'country_id' => 'shipping country',
    ];
    private const MAX = 2000;

    public static function render(?array $node, string $empty = 'none (applies to everything)'): string
    {
        if (!$node) {
            return $empty;
        }
        $text = self::node(self::normalise($node), true);
        if ($text === '') {
            return $empty;
        }
        return mb_strlen($text) > self::MAX ? mb_substr($text, 0, self::MAX) . '…' : $text;
    }

    /**
     * Number of leaf conditions (0 = the rule has no conditions).
     */
    public static function count(?array $node): int
    {
        if (!$node) {
            return 0;
        }
        $node = self::normalise($node);
        if (!$node['conditions']) {
            return self::isCombine($node['type']) ? 0 : 1;
        }
        $n = self::isCombine($node['type']) ? 0 : 1;
        foreach ($node['conditions'] as $child) {
            $n += self::count($child);
        }
        return $n;
    }

    private static function node(array $n, bool $root = false): string
    {
        $short = self::short($n['type']);
        $children = array_values(array_filter(array_map(fn($c) => self::node(self::normalise($c)), $n['conditions'])));
        $agg = strtoupper((string)($n['aggregator'] ?: 'all'));
        $truth = self::truthy($n['value']);
        $list = implode('; ', $children);
        if ($short === 'Combine' || $short === 'Product\Combine') {
            if (!$children) {
                return '';
            }
            if (count($children) === 1 && $truth) {
                return $root ? $children[0] : '(' . $children[0] . ')';
            }
            return sprintf('%s of these are %s: (%s)', $agg, $truth ? 'true' : 'false', $list);
        }
        if ($short === 'Product\Found') {
            return sprintf('cart %s an item with %s of: (%s)', $truth ? 'has' : 'has no', $agg, $list ?: 'any');
        }
        if ($short === 'Product\Subselect') {
            $what = $n['attribute'] === 'base_row_total' ? 'total amount' : 'total quantity';
            return sprintf('%s of items with %s of (%s) %s %s', $what, $agg, $list ?: 'any', self::op($n['operator']), self::value($n['value']));
        }
        if ($short === 'Address') {
            $attr = self::ADDRESS[$n['attribute']] ?? (string)$n['attribute'];
            return sprintf('%s %s %s', $attr, self::op($n['operator']), self::value($n['value']));
        }
        if ($short === 'Product') {
            return sprintf('product %s %s %s', $n['attribute'], self::op($n['operator']), self::value($n['value']));
        }
        $tail = $n['attribute'] !== null && $n['attribute'] !== '' ? sprintf(' %s %s %s', $n['attribute'], self::op($n['operator']), self::value($n['value'])) : '';
        return $short . $tail . ($children ? ' (' . $list . ')' : '');
    }

    private static function normalise(array $node): array
    {
        return [
            'type' => (string)($node['condition_type'] ?? $node['type'] ?? ''),
            'attribute' => $node['attribute_name'] ?? $node['attribute'] ?? null,
            'operator' => $node['operator'] ?? null,
            'value' => $node['value'] ?? null,
            'aggregator' => $node['aggregator_type'] ?? $node['aggregator'] ?? null,
            'conditions' => (array)($node['conditions'] ?? $node['actions'] ?? []),
        ];
    }

    private static function isCombine(string $type): bool
    {
        return in_array(self::short($type), ['Combine', 'Product\Combine'], true);
    }

    /**
     * Class name relative to "...\Rule\Condition\" (e.g. Product\Found); other classes keep their last part.
     */
    private static function short(string $type): string
    {
        $pos = strpos($type, '\\Condition\\');
        if ($pos !== false) {
            return substr($type, $pos + strlen('\\Condition\\'));
        }
        $parts = explode('\\', $type);
        return (string)end($parts);
    }

    private static function op(mixed $operator): string
    {
        return self::OPERATORS[(string)$operator] ?? (string)$operator;
    }

    private static function value(mixed $value): string
    {
        if (is_array($value)) {
            return implode(', ', array_map('strval', $value));
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        return (string)$value;
    }

    private static function truthy(mixed $value): bool
    {
        return $value === null || $value === true || $value === 1 || $value === '1' || $value === 'true';
    }
}
