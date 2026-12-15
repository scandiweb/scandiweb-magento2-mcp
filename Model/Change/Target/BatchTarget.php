<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Change\BatchTargetInterface;
use Scandiweb\Mcp\Model\Change\MultiApplyTargetInterface;
use Scandiweb\Mcp\Model\Change\ScopedAclTargetInterface;
use Scandiweb\Mcp\Model\Change\TargetInterface;

/**
 * Generic batch over a row target (configured in di.xml: product_bulk over ProductTarget, stock_bulk over StockTarget).
 * Values, checks, scope and writes all come from the row target, so a bulk change behaves like N single changes.
 */
class BatchTarget implements BatchTargetInterface
{
    public function __construct(
        private readonly TargetInterface $rowTarget,
        private readonly string $type,
        private readonly string $refLabel = 'SKU',
        private readonly string $rowNoun = 'products'
    ) {
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getRowTarget(): TargetInterface
    {
        return $this->rowTarget;
    }

    public function getRefLabel(): string
    {
        return $this->refLabel;
    }

    public function getRowNoun(): string
    {
        return $this->rowNoun;
    }

    public function requiredPermission(): string
    {
        return $this->rowTarget->requiredPermission();
    }

    public function requiredPermissionsForRef(string $ref): array
    {
        return $this->rowTarget instanceof ScopedAclTargetInterface
            ? $this->rowTarget->requiredPermissionsForRef($ref)
            : [$this->rowTarget->requiredPermission()];
    }

    public function getFields(): array
    {
        return $this->rowTarget->getFields();
    }

    public function load(string $ref, ?int $storeId): array
    {
        throw new LocalizedException(__('A batch has no single value; load its rows.'));
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        throw new LocalizedException(__('A batch is applied row by row.'));
    }

    public function applyRows(array $valuesByRef, ?int $storeId): void
    {
        if ($this->rowTarget instanceof MultiApplyTargetInterface) {
            $this->rowTarget->applyMany($valuesByRef, $storeId);
            return;
        }
        foreach ($valuesByRef as $ref => $values) {
            $this->rowTarget->apply((string)$ref, $storeId, $values);
        }
    }
}
