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
use Magento\Cms\Api\Data\BlockInterfaceFactory;
use Magento\Cms\Api\Data\PageInterfaceFactory;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;

/**
 * Deletes a CMS page or block (one instance per kind, set in di.xml). The whole record is kept with the change, so
 * Revert creates it again with the same identifier, content and store views, under a new id.
 */
class CmsDeleteTarget implements PreparingTargetInterface, RevertibleActionTargetInterface
{
    /** Not copied back on Revert: ids, timestamps and values Magento derives on load. */
    private const SKIP = ['page_id', 'block_id', 'row_id', 'created_in', 'updated_in', 'creation_time', 'update_time', 'store_id', 'stores', '_first_store_id', 'store_code'];

    public function __construct(
        private readonly PageRepositoryInterface $pageRepository,
        private readonly PageInterfaceFactory $pageFactory,
        private readonly BlockRepositoryInterface $blockRepository,
        private readonly BlockInterfaceFactory $blockFactory,
        private readonly CmsCreateTarget $createTarget,
        private readonly CatalogScope $scope,
        private readonly ResourceConnection $resource,
        private readonly string $entity = 'page'
    ) {
    }

    public function getType(): string
    {
        return $this->isPage() ? 'cms_page_delete' : 'cms_block_delete';
    }

    public function requiredPermission(): string
    {
        return $this->isPage() ? 'Magento_Cms::page_delete' : 'Magento_Cms::block';
    }

    public function getFields(): array
    {
        return ['action' => 'text', 'params' => 'text', 'what_happens' => 'text', 'undo' => 'text'];
    }

    public function load(string $ref, ?int $storeId): array
    {
        return ['label' => $ref, 'values' => []];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $this->execute($values);
    }

    public function requiredPermissionsFor(array $payload): array
    {
        return [$this->requiredPermission()];
    }

    public function isRevertible(array $payload): bool
    {
        return true;
    }

    public function getRevertAclResourcesFor(array $payload): array
    {
        return [$this->isPage() ? 'Magento_Cms::save' : 'Magento_Cms::block'];
    }

    public function prepare(array $in): array
    {
        $id = (int)($in['id'] ?? 0);
        $item = $this->item($id);
        $noun = $this->isPage() ? 'page' : 'block';
        $record = $this->record($item);
        $lines = [sprintf('Deletes CMS %s #%d "%s" (identifier "%s").', $noun, $id, $item->getTitle(), $item->getIdentifier())];
        $warnings = [];
        if ($this->isPage()) {
            $lines[] = sprintf('Its URL /%s stops working in its store views.', $item->getIdentifier());
            if ($item->getIdentifier() === 'home' || $item->getIdentifier() === 'no-route') {
                $warnings[] = sprintf('"%s" is a page Magento itself uses (home page or 404 page by default).', $item->getIdentifier());
            }
        } else {
            $places = $this->placements($id, (string)$item->getIdentifier());
            $warnings[] = $places
                ? sprintf('It is shown on: %s. Those places show nothing after the delete; Revert gives the block a new id, so places that use the id must be updated.', implode('; ', $places))
                : 'No CMS page, block or widget places it by its id or identifier (content set in templates or layout XML is not checked).';
        }
        if ($item->isActive()) {
            $warnings[] = sprintf('The %s is enabled, so customers see it now. Disabling it is the gentler option.', $noun);
        }
        return [
            'ref' => (string)$id,
            'label' => sprintf('Delete CMS %s #%d %s', $noun, $id, $item->getIdentifier()),
            'payload' => [
                'action' => 'delete',
                'params' => ['id' => $id, 'snapshot' => $this->createTarget->snapshot($id)],
                'record' => $record,
                'what_happens' => $lines,
                'warnings' => $warnings,
                'undo' => sprintf('creates the %s again with the same identifier, content and store views (new id)', $noun),
            ],
            'warnings' => $warnings,
        ];
    }

    public function execute(array $payload): mixed
    {
        $p = (array)$payload['params'];
        $id = (int)$p['id'];
        if ($this->createTarget->snapshot($id) !== (array)$p['snapshot']) {
            throw new LocalizedException(__('CMS %1 #%2 was changed after the deletion was proposed; nothing was deleted. Propose it again if it should still go.', $this->entity, $id));
        }
        $this->scope->run(fn() => $this->isPage() ? $this->pageRepository->deleteById($id) : $this->blockRepository->deleteById($id));
        return ['deleted' => $id];
    }

    public function revertAction(array $payload, mixed $result = null): mixed
    {
        $record = (array)($payload['record'] ?? []);
        if (!$record) {
            throw new LocalizedException(__('The deleted %1 was not recorded.', $this->entity));
        }
        $newId = $this->scope->run(function () use ($record) {
            $item = $this->isPage() ? $this->pageFactory->create() : $this->blockFactory->create();
            foreach ($record as $field => $value) {
                $item->setData($field === 'stores' ? 'store_id' : $field, $value);
            }
            return (int)($this->isPage() ? $this->pageRepository->save($item) : $this->blockRepository->save($item))->getId();
        });
        return ['note' => sprintf('CMS %s "%s" created again as #%d.', $this->entity, $record['identifier'] ?? '', $newId)];
    }

    private function record(object $item): array
    {
        $record = [];
        foreach ($item->getData() as $field => $value) {
            if (!in_array($field, self::SKIP, true) && (is_scalar($value) || $value === null)) {
                $record[$field] = $value;
            }
        }
        $record['stores'] = array_map('intval', (array)$item->getData('store_id'));
        return $record;
    }

    private function item(int $id): object
    {
        try {
            return $this->isPage() ? $this->pageRepository->getById($id) : $this->blockRepository->getById($id);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No CMS %1 with id %2.', $this->entity, $id));
        }
    }

    private function isPage(): bool
    {
        return $this->entity === 'page';
    }

    /** @return string[] CMS pages, blocks and widget instances whose content places this block by id or identifier */
    private function placements(int $id, string $identifier): array
    {
        $db = $this->resource->getConnection();
        $patterns = [];
        foreach (array_unique([(string)$id, $identifier]) as $key) {
            array_push($patterns, 'block_id="' . $key . '"', "block_id='" . $key . "'", 'block_id=\\"' . $key . '\\"', '{{block id="' . $key . '"', 'block_id=&quot;' . $key . '&quot;');
        }
        $matches = static function (string $column) use ($db, $patterns): string {
            return implode(' OR ', array_map(static fn(string $p) => $db->quoteInto($column . ' LIKE ?', '%' . $p . '%'), $patterns));
        };
        $places = [];
        $pages = $db->select()->from($this->resource->getTableName('cms_page'), ['page_id', 'title', 'identifier'])->where($matches('content'))->limit(10);
        foreach ($db->fetchAll($pages) as $row) {
            $places[] = sprintf('page #%d "%s" (/%s)', $row['page_id'], $row['title'], $row['identifier']);
        }
        $blocks = $db->select()->from($this->resource->getTableName('cms_block'), ['block_id', 'title'])->where($matches('content'))->where('block_id <> ?', $id)->limit(10);
        foreach ($db->fetchAll($blocks) as $row) {
            $places[] = sprintf('block #%d "%s"', $row['block_id'], $row['title']);
        }
        $widgetTable = $this->resource->getTableName('widget_instance');
        if ($db->isTableExists($widgetTable)) {
            $widgets = $db->select()->from($widgetTable, ['instance_id', 'title'])
                ->where($db->quoteInto('widget_parameters LIKE ?', '%"block_id":"' . $id . '"%') . ' OR ' . $db->quoteInto('widget_parameters LIKE ?', '%"block_id":"' . $identifier . '"%'))->limit(10);
            foreach ($db->fetchAll($widgets) as $row) {
                $places[] = sprintf('widget #%d "%s"', $row['instance_id'], $row['title']);
            }
        }
        return $places;
    }
}
