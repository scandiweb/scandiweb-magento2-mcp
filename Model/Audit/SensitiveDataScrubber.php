<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Audit;

/**
 * Blanks values under personal-data keys and masks e-mail addresses inside free text, before anything is stored.
 * Custom attributes come as {"attribute_code": "mobile", "value": "..."}, so their value is judged by the code.
 */
class SensitiveDataScrubber
{
    private const KEY_PATTERN = '/e-?mail|phone|mobile|telephone|fax|street|address|postcode|zip|firstname|lastname|middlename|^name$|'
        . '^(customer_)?(prefix|suffix|gender)$|^company$|dob|birth|taxvat|vat_id|(^|_)ip$|remote_addr|ip_address|forwarded_for|'
        . 'customer_note$|owner|account_?holder|account_name|account_number|routing_number|^cc_(number|last_?4|cid|ss_issue|exp)|'
        . 'protect_code|^confirmation$|password|token|secret|card|iban/i';
    /** Free text and gift messages: names and phone numbers hide in them. */
    private const EXTRA_PATTERN = '/(^|_)comment$|^(sender|recipient)$|^message$|additional_info|additional_information|'
        . '(^|_)(customer|billing|shipping|recipient|receiver|sender|contact|buyer|payer|full|company|user|nick)_?name$|^nickname$/i';
    private const EMAIL_PATTERN = '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i';

    /** Whether a field name holds personal data (also used to refuse filtering and sorting on it). */
    public static function isPersonal(string $field): bool
    {
        return (bool)preg_match(self::KEY_PATTERN, $field) || (bool)preg_match(self::EXTRA_PATTERN, $field);
    }

    /**
     * Scrubs any decoded value (an API response, tool arguments, a string) for a reader without the personal-data permission.
     */
    public function scrub(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null && self::isPersonal($key) && !is_array($value)) {
            return '[redacted]';
        }
        if ($key !== null && preg_match(self::KEY_PATTERN, $key)) {
            return '[redacted]';
        }
        // What a buyer typed into a product option (engraving, a phone number); ids of chosen options stay.
        if ($key === 'file_info' || ($key === 'option_value' && !preg_match('/^\d{1,6}(,\d{1,6})*$/', is_scalar($value) ? (string)$value : ''))) {
            return '[redacted]';
        }
        foreach (['attribute_code', 'key'] as $nameKey) {
            if (is_array($value) && is_string($value[$nameKey] ?? null) && array_key_exists('value', $value) && self::isPersonal($value[$nameKey])) {
                $value['value'] = '[redacted]';
            }
        }
        return match (true) {
            is_string($value) => preg_replace(self::EMAIL_PATTERN, '[email]', $value),
            is_array($value) => array_combine(
                array_keys($value),
                array_map(fn($k, $v) => $this->scrub($v, is_string($k) ? $k : null), array_keys($value), $value)
            ),
            default => $value,
        };
    }
}
