<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Scandiweb\Mcp\Model\Change\TargetInterface;

/**
 * CMS blocks have no per-store values (a block is assigned to store views), so store_id is ignored.
 * Layout XML and design fields are deliberately not changeable.
 */
class CmsBlockTarget implements TargetInterface
{
    private const FIELDS = ['title' => 'string', 'content' => 'html', 'is_active' => 'bool'];

    public function __construct(private readonly BlockRepositoryInterface $repository)
    {
    }

    public function getType(): string
    {
        return 'cms_block';
    }

    public function requiredPermission(): string
    {
        return 'Magento_Cms::block';
    }

    public function getFields(): array
    {
        return self::FIELDS;
    }

    public function load(string $ref, ?int $storeId): array
    {
        $item = $this->get($ref);
        $values = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $values[$field] = $field === 'is_active' ? (bool)$item->isActive() : $item->getData($field);
        }
        return ['label' => sprintf('%s (id %d, %s)', $item->getTitle(), $item->getId(), $item->getIdentifier()), 'values' => $values];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $item = $this->get($ref);
        foreach ($values as $field => $value) {
            $item->setData($field, $field === 'is_active' ? (int)$value : $value);
        }
        $this->repository->save($item);
    }

    private function get(string $ref)
    {
        try {
            return $this->repository->getById((int)$ref);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No CMS block with id %1.', $ref));
        }
    }
}
