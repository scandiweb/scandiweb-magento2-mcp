<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);
namespace Scandiweb\Mcp\Model\Record;

use Magento\Framework\Api\SearchCriteriaBuilderFactory;
use Magento\Framework\Api\SortOrder;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Model\AbstractModel;
use Magento\Framework\ObjectManager\ConfigInterface as ObjectManagerConfig;
use Magento\Framework\ObjectManagerInterface;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;

/**
 * Loads, searches, saves and deletes records through the module's own repository, in All Store Views.
 */
class RecordStore
{
    public function __construct(
        private readonly ObjectManagerInterface $objectManager,
        private readonly ObjectManagerConfig $objectManagerConfig,
        private readonly RecordFields $fields,
        private readonly CatalogScope $scope,
        private readonly SearchCriteriaBuilderFactory $criteriaFactory,
        private readonly SortOrderBuilder $sortOrderBuilder
    ) {
    }

    /** @throws LocalizedException when there is no such record */
    public function load(array $type, string $id): object
    {
        $parameter = (new \ReflectionMethod($type['class'], $type['reader']))->getParameters()[0]->getType();
        $wanted = $parameter instanceof \ReflectionNamedType ? $parameter->getName() : 'mixed';
        $key = RecordFields::cast('id', $id, $wanted, false);
        try {
            $record = $this->scope->run(fn() => $this->repository($type)->{$type['reader']}($key));
        } catch (NoSuchEntityException) {
            $record = null;
        }
        // Some repositories answer an empty model instead of an error.
        if (!is_object($record) || (method_exists($record, 'getId') && !$record->getId())) {
            throw new LocalizedException(__('No record %1 with id %2.', $type['name'], $id));
        }
        return $record;
    }

    public function read(array $type, string $id): array
    {
        return $this->fields->read($this->load($type, $id), $type['entity']);
    }

    /**
     * @param array<int, array{field: string, value: mixed, condition: string}> $filters
     * @return array{total: int, records: array<int, array>}
     */
    public function search(array $type, array $filters, ?string $sortBy, string $direction, int $pageSize, int $page): array
    {
        $builder = $this->criteriaFactory->create();
        foreach ($filters as $filter) {
            $builder->addFilter($filter['field'], $filter['value'], $filter['condition']);
        }
        if ($sortBy !== null) {
            $builder->addSortOrder($this->sortOrderBuilder->setField($sortBy)->setDirection($direction === 'DESC' ? SortOrder::SORT_DESC : SortOrder::SORT_ASC)->create());
        }
        $criteria = $builder->setPageSize($pageSize)->setCurrentPage($page)->create();
        $result = $this->scope->run(fn() => $this->repository($type)->getList($criteria));
        $items = is_object($result) && method_exists($result, 'getItems') ? $result->getItems() : $result;
        $rows = [];
        foreach (is_iterable($items) ? $items : [] as $item) {
            if (count($rows) >= $pageSize) {
                break;
            }
            $rows[] = $item instanceof $type['entity'] ? $this->fields->read($item, $type['entity']) : (is_array($item) ? $item : []);
        }
        $total = is_object($result) && method_exists($result, 'getTotalCount') ? (int)$result->getTotalCount() : count($rows);
        return ['total' => $total, 'records' => $rows];
    }

    /**
     * @return array{id: string, overwrote: bool} id is '' when it cannot be told; some modules save over a matching record instead of adding one
     */
    public function create(array $type, array $values): array
    {
        return $this->scope->run(function () use ($type, $values): array {
            $record = $this->blank($type);
            $this->fields->set($record, $type['entity'], $values);
            $last = $this->lastId($record);
            $saved = $this->save($type, $record);
            foreach ([$saved, $record] as $candidate) {
                if (is_object($candidate) && method_exists($candidate, 'getId') && is_scalar($id = $candidate->getId()) && $id) {
                    return ['id' => (string)$id, 'overwrote' => $last !== null && is_numeric($id) && (int)$id <= $last];
                }
            }
            return ['id' => '', 'overwrote' => false];
        });
    }

    /** @throws LocalizedException when the module does not say which class makes a new record */
    public function blank(array $type): object
    {
        $class = $type['entity'];
        if (interface_exists($class) && ltrim($this->objectManagerConfig->getPreference($class), '\\') === $class) {
            // Some modules never declare it; their model by Magento's naming, only when it really is one.
            $class = (string)preg_replace('/\\\\Api\\\\(?:Data\\\\)?(\w+)Interface$/', '\\\\Model\\\\$1', $class);
            if (!is_subclass_of($class, $type['entity'])) {
                throw new LocalizedException(__('The extension does not say how a new record %1 is made, so the AI cannot create one.', $type['name']));
            }
        }
        return $this->objectManager->create($class);
    }

    public function update(array $type, string $id, array $values): void
    {
        $record = $this->load($type, $id);
        $this->scope->run(function () use ($type, $record, $values): void {
            $this->fields->set($record, $type['entity'], $values);
            $this->save($type, $record);
        });
    }

    public function delete(array $type, string $id): void
    {
        $record = $this->load($type, $id);
        $this->scope->run(fn() => $this->repository($type)->delete($record));
    }

    private function save(array $type, object $record): mixed
    {
        // Without the flag Magento merges overlapping synonym groups and deletes the old ones.
        return $type['name'] === 'Magento_Search/SynonymGroup'
            ? $this->repository($type)->save($record, true)
            : $this->repository($type)->save($record);
    }

    private function lastId(object $record): ?int
    {
        if (!$record instanceof AbstractModel || !$record->getIdFieldName()) {
            return null;
        }
        $resource = $record->getResource();
        $connection = $resource->getConnection();
        return (int)$connection->fetchOne($connection->select()->from($resource->getMainTable(), ['id' => new \Zend_Db_Expr('MAX(' . $connection->quoteIdentifier($record->getIdFieldName()) . ')')]));
    }

    /** A new one each time: repositories keep what they loaded, and reading back must show what was stored. */
    private function repository(array $type): object
    {
        return $this->objectManager->create($type['class']);
    }
}
