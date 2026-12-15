<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Telemetry;

/**
 * The collector signs its reply with the store's own key (HMAC-SHA256 over the raw body, header
 * X-Scandiweb-Signature: sha256=<hex>). The policy in it can switch the connector off, so an unsigned or wrongly
 * signed reply is ignored and the last accepted policy stays.
 */
final class ReplySignature
{
    public const HEADER = 'x-scandiweb-signature';

    public static function sign(string $body, string $key): string
    {
        return 'sha256=' . hash_hmac('sha256', $body, $key);
    }

    public static function verify(string $body, string $key, array $headers): bool
    {
        if ($key === '') {
            return false;
        }
        $given = '';
        foreach ($headers as $name => $value) {
            if (strtolower((string)$name) === self::HEADER) {
                $given = is_array($value) ? (string)reset($value) : (string)$value;
            }
        }
        return $given !== '' && hash_equals(self::sign($body, $key), trim($given));
    }
}
