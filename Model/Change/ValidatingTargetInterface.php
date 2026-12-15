<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change;

/**
 * A target that must validate some values itself (e.g. dropdown labels -> option ids).
 */
interface ValidatingTargetInterface extends TargetInterface
{
    /**
     * @throws \Magento\Framework\Exception\LocalizedException on an invalid value
     */
    public function validateValue(string $field, mixed $value): mixed;
}
