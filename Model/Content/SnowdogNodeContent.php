<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Content;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

/**
 * What Snowdog expects in a node's content: cms_page and cms_block the page or block IDENTIFIER (Snowdog looks them up
 * by identifier; an id renders as "#"), category, category_child and product the entity id, custom_url the URL.
 * A page or block may be given by id or identifier and is stored by identifier.
 */
class SnowdogNodeContent
{
    private const CMS = ['cms_page' => ['cms_page', 'page_id', 'CMS page'], 'cms_block' => ['cms_block', 'block_id', 'CMS block']];
    private const ENTITIES = ['category' => ['catalog_category_entity', 'category'], 'category_child' => ['catalog_category_entity', 'category'],
        'product' => ['catalog_product_entity', 'product']];

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * @throws LocalizedException when the page, block, category or product does not exist
     */
    public function normalise(string $type, mixed $content): ?string
    {
        $value = $content === null ? '' : trim((string)$content);
        if (isset(self::CMS[$type])) {
            [$table, $idField, $label] = self::CMS[$type];
            if ($value === '') {
                throw new LocalizedException(__('content is required for a %1 item: the %2 id or identifier.', $type, $label));
            }
            return $this->identifier($table, $idField, $value)
                ?? throw new LocalizedException(__('No %1 with id or identifier %2.', $label, $value));
        }
        if (isset(self::ENTITIES[$type])) {
            [$table, $label] = self::ENTITIES[$type];
            if ($value === '') {
                throw new LocalizedException(__('content is required for a %1 item: the %2 id.', $type, $label));
            }
            if (!ctype_digit($value) || !$this->exists($table, (int)$value)) {
                throw new LocalizedException(__('No %1 with id %2.', $label, $value));
            }
            return (string)(int)$value;
        }
        return $content === null ? null : (string)$content;
    }

    private function identifier(string $table, string $idField, string $value): ?string
    {
        $connection = $this->resource->getConnection();
        $select = fn(string $field, $match) => $connection->select()
            ->from($this->resource->getTableName($table), ['identifier'])->where($field . ' = ?', $match)->limit(1);
        $found = ctype_digit($value) ? $connection->fetchOne($select($idField, (int)$value)) : false;
        if ($found === false || $found === null) {
            $found = $connection->fetchOne($select('identifier', $value));
        }
        return $found === false || $found === null ? null : (string)$found;
    }

    private function exists(string $table, int $id): bool
    {
        $connection = $this->resource->getConnection();
        return (bool)$connection->fetchOne($connection->select()
            ->from($this->resource->getTableName($table), ['entity_id'])->where('entity_id = ?', $id)->limit(1));
    }
}
