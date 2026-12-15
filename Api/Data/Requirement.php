<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Api\Data;

/**
 * Something a tool needs from the store it runs on. Checked by Model\Compat\Environment; when unmet the tool is
 * hidden and a call answers "Not supported in this store: needs …".
 */
final class Requirement
{
    public const MAGENTO = 'magento';
    public const EDITION = 'edition';
    public const MODULE = 'module';
    public const FEATURE = 'feature';

    /** Edition values: Commerce = Adobe Commerce with or without B2B. */
    public const COMMERCE = 'Commerce';
    public const B2B = 'B2B';

    private function __construct(
        public readonly string $kind,
        public readonly string $value,
        public readonly string $label = ''
    ) {
    }

    /** Version constraint on the Magento release, e.g. ">=2.4.7" or ">=2.4.6 <2.4.9". */
    public static function magento(string $constraint): self
    {
        return new self(self::MAGENTO, $constraint);
    }

    public static function edition(string $edition): self
    {
        if (!in_array($edition, [self::COMMERCE, self::B2B], true)) {
            throw new \InvalidArgumentException('Edition must be Commerce or B2B.');
        }
        return new self(self::EDITION, $edition);
    }

    /** Any Magento module by name; $label is the plain-language name shown to the user. */
    public static function module(string $module, string $label = ''): self
    {
        return new self(self::MODULE, $module, $label);
    }

    /** A feature known to Environment (Environment::HYVA_CMS, ::MSI …). */
    public static function feature(string $feature): self
    {
        return new self(self::FEATURE, $feature);
    }
}
