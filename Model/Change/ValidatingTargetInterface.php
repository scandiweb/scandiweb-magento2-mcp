<?php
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
