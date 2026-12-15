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
use Scandiweb\Mcp\Model\Acl\RoleScope;
use Scandiweb\Mcp\Model\Acl\ScopeRules;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Change\AdvisingTargetInterface;
use Scandiweb\Mcp\Model\Change\RoleScopedTargetInterface;
use Scandiweb\Mcp\Model\Change\ValidatingTargetInterface;

/**
 * One row of a category bulk change: CategoryTarget with the store view in the ref ("15" = All Store Views,
 * "15@2" = store view 2), so one batch can cover several store views. Every read and write is CategoryTarget's.
 */
class CategoryRowTarget implements ValidatingTargetInterface, AdvisingTargetInterface, RoleScopedTargetInterface
{
    public const TYPE = 'category_row';

    public function __construct(
        private readonly CategoryTarget $category,
        private readonly ScopeRules $rules,
        private readonly CatalogScope $scope
    ) {
    }

    public static function ref(int $categoryId, int $storeId): string
    {
        return $storeId ? $categoryId . '@' . $storeId : (string)$categoryId;
    }

    /** @return array{0: int, 1: int} category id, store id */
    public static function parse(string $ref): array
    {
        if (!preg_match('/^(\d+)(?:@(\d+))?$/', $ref, $m)) {
            throw new LocalizedException(__('Bad category reference "%1".', $ref));
        }
        return [(int)$m[1], (int)($m[2] ?? 0)];
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return $this->category->requiredPermission();
    }

    public function getFields(): array
    {
        return $this->category->getFields();
    }

    public function validateValue(string $field, mixed $value): mixed
    {
        return $this->category->validateValue($field, $value);
    }

    public function load(string $ref, ?int $storeId): array
    {
        [$id, $store] = self::parse($ref);
        $loaded = $this->category->load((string)$id, $store ?: null);
        $loaded['label'] .= $store ? ' · store view ' . ($this->scope->storeViews()[$store] ?? '#' . $store) : ' · All Store Views';
        return $loaded;
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        [$id, $store] = self::parse($ref);
        $this->category->apply((string)$id, $store ?: null, $values);
    }

    public function advise(string $ref, ?int $storeId, array $before, array $after): array
    {
        [$id, $store] = self::parse($ref);
        return $this->category->advise((string)$id, $store ?: null, $before, $after);
    }

    public function assertInScope(RoleScope $scope, string $ref, ?int $storeId, array $values): void
    {
        [$id, $store] = self::parse($ref);
        $this->rules->assertCategoryChange($scope, $id, $store ?: null, array_keys($values));
    }
}
