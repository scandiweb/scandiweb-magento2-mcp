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
 * A target that checks the values as they would be after the change, not field by field.
 */
interface CheckingTargetInterface extends TargetInterface
{
    /**
     * @param array<string, mixed> $resulting every field's value after the change
     * @return string[] warnings to show with the proposal
     * @throws \Magento\Framework\Exception\LocalizedException when the result is invalid
     */
    public function check(array $resulting, array $changed): array;
}
