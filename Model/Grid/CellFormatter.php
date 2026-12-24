<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Grid;

use Scandiweb\Mcp\Model\Privacy\CustomerDataGuard;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

/** A grid cell as short plain text, without secrets and, unless allowed, without personal data. */
class CellFormatter
{
    private const MAX_LENGTH = 300;
    /** Long numbers in these are product codes, not phone numbers. */
    private const PRODUCT_CODE = '/(^|_)(sku|ean|gtin|upc|mpn|barcode)s?$/i';

    public function __construct(private readonly PiiMasker $piiMasker)
    {
    }

    /**
     * No union return type: Magento before 2.4.6 cannot generate an interceptor for it.
     *
     * @param array<string, string> $options value => label
     * @return string|int|float|null
     */
    public function format(mixed $value, array $options, bool $personal, string $column = ''): mixed
    {
        if (is_array($value)) {
            $value = implode(', ', array_filter($value, 'is_scalar'));
        } elseif ($value instanceof \Stringable) {
            $value = (string)$value;
        }
        if (!is_scalar($value) || $value === '') {
            return null;
        }
        if ($personal) {
            return $this->piiMasker->isHidden() ? CustomerDataGuard::HIDDEN : '[redacted]';
        }
        if (is_int($value) && !$options || is_float($value)) {
            return $value;
        }
        $text = self::label((string)$value, $options);
        if (!$this->piiMasker->canSeePii() && preg_match('/^\s*[\[{]/', $text) && is_array(json_decode($text, true))) {
            return '[raw data, not shown]';
        }
        $text = trim((string)preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $text)), ENT_QUOTES | ENT_HTML5)));
        if (!self::isPlain($text) && !(preg_match(self::PRODUCT_CODE, $column) && preg_match('/^[\w.\/ -]{1,64}$/', $text))) {
            $text = $this->piiMasker->text($text);
        }
        return mb_strlen($text) > self::MAX_LENGTH ? mb_substr($text, 0, self::MAX_LENGTH) . '…' : $text;
    }

    /** Ids, prices and dates: the phone number filter would hide them. */
    private static function isPlain(string $text): bool
    {
        return (bool)preg_match('/^(-?\d{1,12}(\.\d+)?|\d{4}-\d\d-\d\d([ T]\d\d:\d\d(:\d\d)?)?)$/', $text);
    }

    private static function label(string $value, array $options): string
    {
        if (isset($options[$value]) && $options[$value] !== '') {
            return $options[$value];
        }
        $parts = explode(',', $value);
        if ($options && count($parts) > 1) {
            return implode(', ', array_map(static fn(string $p): string => $options[trim($p)] ?? trim($p), $parts));
        }
        return $value;
    }
}
