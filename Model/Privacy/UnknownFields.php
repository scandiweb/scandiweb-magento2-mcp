<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);
namespace Scandiweb\Mcp\Model\Privacy;

use Scandiweb\Mcp\Model\Audit\SensitiveDataScrubber;

/**
 * SensitiveDataScrubber knows personal data by field name. An extension may keep it under any name ("delivery_wish"),
 * so in a record about a person a text in a field nobody knows is held back. Other records stay readable.
 */
class UnknownFields
{
    public const HIDDEN = '[hidden: unknown field]';

    /** Magento puts what modules and merchants add to its own records here. */
    private const ADDED_BY_OTHERS = ['extension_attributes', 'custom_attributes'];
    private const PERSON_LINK = '/^(customer|user|order|quote|company|person|subscriber|member|contact)_?(id|increment_id|number)$/i';
    private const KNOWN_FIELD = '/(^|_)(ids?|status|type|code|sku|currency|method|qty|count|total|amount|price|tax|rate|weight|position|sort_order|'
        . 'date|from|to|enabled|active|store|store_name|website|locale|version|title|label)$|_at$/i';
    /** Short numbers and dates; seven digits or more could be a phone or document number. */
    private const PLAIN_VALUE = '/^(-?\d{1,6}|-?\d{1,9}\.\d{1,4}|\d{4}-\d\d-\d\d([ T][\d:.+Z-]*)?|)$/';

    /**
     * @param bool $foreign the whole answer comes from an extension's API, not from Magento's own
     */
    public static function hide(mixed $value, bool $foreign, bool $person = false): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $person = $person || self::isAboutPerson($value);
        $attribute = $value['attribute_code'] ?? null;
        foreach ($value as $key => $item) {
            $name = $key === 'value' && is_string($attribute) ? $attribute : (string)$key;
            if (is_array($item)) {
                $value[$key] = self::hide($item, $foreign || in_array($key, self::ADDED_BY_OTHERS, true), $person);
            } elseif ($foreign && $person && $key !== 'attribute_code' && !self::isKnown($name, $item)) {
                $value[$key] = self::HIDDEN;
            }
        }
        return $value;
    }

    /** "name" alone proves nothing: rules, blocks and products have one too. */
    private static function isAboutPerson(array $record): bool
    {
        foreach (array_keys($record) as $key) {
            if (is_string($key) && $key !== 'name' && (preg_match(self::PERSON_LINK, $key) || SensitiveDataScrubber::isPersonal($key))) {
                return true;
            }
        }
        return false;
    }

    private static function isKnown(string $field, mixed $value): bool
    {
        return $value === null || is_bool($value) || preg_match(self::PLAIN_VALUE, (string)$value)
            || preg_match('/^\[(redacted|hidden|email)/', (string)$value) || preg_match(self::KNOWN_FIELD, $field);
    }
}
