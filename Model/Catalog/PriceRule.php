<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);
namespace Scandiweb\Mcp\Model\Catalog;

use Magento\Framework\Exception\LocalizedException;

/**
 * Works out new prices from a rule such as "-10%, ending in .99".
 */
class PriceRule
{
    public const ROUND = ['0.01', '0.05', '0.1', '1', 'x.99', 'x.95'];
    public const PROPERTIES = [
        'by_percent' => ['type' => 'number', 'minimum' => -95, 'maximum' => 500, 'description' => 'Change of the current value, e.g. -10 or 5'],
        'by_amount' => ['type' => 'number', 'description' => 'Added to the current value; negative lowers it'],
        'round' => ['type' => 'string', 'enum' => self::ROUND, 'description' => 'Nearest step, or nearest price ending in .99 / .95; default 0.01'],
    ];

    /**
     * @param array{price?: array, special_price?: array} $rules
     * @throws LocalizedException
     */
    public static function assertValid(array $rules): void
    {
        foreach ($rules as $field => $rule) {
            $how = array_diff(array_keys($rule), ['round']);
            if (count($how) !== 1) {
                throw new LocalizedException(__('%1 needs exactly one of: %2.', $field, $field === 'price' ? 'by_percent, by_amount' : 'percent_off_price, by_percent, by_amount, remove'));
            }
            if (($rule['remove'] ?? true) !== true) {
                throw new LocalizedException(__('special_price: "remove" can only be true.'));
            }
        }
    }

    /**
     * @return array{0: array<string, float|null>, 1: string|null} new values, or why this product is left out
     * @throws LocalizedException when a new price would not be above zero
     */
    public static function apply(array $rules, ?float $price, ?float $special): array
    {
        $new = [];
        if (isset($rules['price'])) {
            if (!$price) {
                return [[], 'no price of its own'];
            }
            $new['price'] = self::changed('price', $price, $rules['price']);
        }
        $rule = $rules['special_price'] ?? null;
        if ($rule === null) {
            return [$new, null];
        }
        if (isset($rule['remove'])) {
            return [$new + ['special_price' => null], null];
        }
        if (isset($rule['percent_off_price'])) {
            $base = $new['price'] ?? $price;
            if (!$base) {
                return [[], 'no price of its own'];
            }
            return [$new + ['special_price' => self::changed('special_price', $base, ['by_percent' => -$rule['percent_off_price']] + $rule)], null];
        }
        if (!$special) {
            // A price rule in the same call still counts for this product.
            return [$new, $new ? null : 'no special price'];
        }
        return [$new + ['special_price' => self::changed('special_price', $special, $rule)], null];
    }

    private static function changed(string $field, float $value, array $rule): float
    {
        $result = self::round(isset($rule['by_percent']) ? $value * (1 + $rule['by_percent'] / 100) : $value + $rule['by_amount'], (string)($rule['round'] ?? '0.01'));
        if ($result <= 0) {
            throw new LocalizedException(__('%1 %2 would become %3', $field, $value, $result));
        }
        return $result;
    }

    public static function round(float $value, string $to): float
    {
        if (str_starts_with($to, 'x')) {
            $end = (float)substr($to, 1);
            return round(max(0, round($value - $end, 0)) + $end, 2);
        }
        // Without the inner round 1.005 is stored as 1.00499… and goes down.
        return round(round(round($value / (float)$to, 6)) * (float)$to, 2);
    }
}
