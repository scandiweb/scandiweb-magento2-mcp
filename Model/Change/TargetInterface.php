<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change;

/**
 * Something an AI may propose to change. Only the fields listed in getFields() can ever be written.
 */
interface TargetInterface
{
    public function getType(): string;

    /** Magento ACL resource the approving admin must have. */
    public function requiredPermission(): string;

    /**
     * @return array<string, string> field => kind: string, text, html, price, bool, date
     */
    public function getFields(): array;

    /**
     * @return array{label: string, values: array<string, mixed>} current values of getFields()
     * @throws \Magento\Framework\Exception\LocalizedException when the entity does not exist
     */
    public function load(string $ref, ?int $storeId): array;

    /**
     * @param array<string, mixed> $values subset of getFields()
     */
    public function apply(string $ref, ?int $storeId, array $values): void;
}
