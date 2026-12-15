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
 */
class SensitiveDataScrubber
{
    private const KEY_PATTERN = '/e-?mail|phone|telephone|fax|street|address|postcode|zip|firstname|lastname|middlename|^name$|dob|birth|taxvat|vat_id|password|token|secret|card|iban/i';
    private const EMAIL_PATTERN = '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i';

    public function scrub(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null && preg_match(self::KEY_PATTERN, $key)) {
            return '[redacted]';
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
