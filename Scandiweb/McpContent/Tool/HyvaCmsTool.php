<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_McpContent
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\McpContent\Tool;

use Magento\Cms\Api\BlockRepositoryInterface as CmsBlockRepositoryInterface;
use Magento\Cms\Api\PageRepositoryInterface as CmsPageRepositoryInterface;
use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * MCP tool for Hyvä liveview CMS content — the layer that actually renders on a
 * Hyvä storefront.
 *
 * On this store, most CMS blocks and the home page have a Hyvä liveview companion
 * (hyva_commerce_cms_block / _page) keyed to the native CMS entity. When liveview
 * is enabled, Hyva\CmsMagento\Plugin\Model\Block::afterGetContent replaces the
 * native `content` with the rendered Hyvä `published_content` (a JSON component
 * tree). That is why editing native CMS content had no visible effect. This tool
 * reads and writes that JSON tree through the Hyvä repositories, so text/content
 * changes actually reach visitors.
 *
 * The Hyvä module is a soft dependency: all Hyvä classes are resolved lazily via
 * the ObjectManager (mirroring RestApiTool's approach), so the module loads and
 * this tool degrades gracefully on non-Hyvä stores.
 */
class HyvaCmsTool extends AbstractContentTool
{
    private const HYVA_MODULE = 'Hyva_CmsMagento';

    public function __construct(
        AclBuilder $aclBuilder,
        Registry $registry,
        ModuleManager $moduleManager,
        ObjectManagerInterface $objectManager,
        private CmsBlockRepositoryInterface $cmsBlockRepository,
        private CmsPageRepositoryInterface $cmsPageRepository,
        private SearchCriteriaBuilder $searchCriteriaBuilder,
        private Json $json
    ) {
        parent::__construct(
            $aclBuilder,
            $registry,
            $moduleManager,
            $objectManager
        );
    }

    public function getTitle(): string
    {
        return (string)__('Hyvä Liveview CMS');
    }

    public function getDescription(): string
    {
        return 'Read and write Hyvä liveview CMS content — the content that actually renders on the Hyvä storefront '
            . 'for blocks/pages with liveview enabled (editing the native CMS "content" has NO effect on these). '
            . 'Set entity_type to "block" or "page" and identify the native entity by "entity_id" or "identifier". '
            . 'Actions: list | get | replace_text | set_content | set_liveview_enabled. '
            . 'get returns is_liveview_enabled, the parsed draft/published JSON component tree, and a flat list of '
            . 'editable_nodes — every editable text leaf with its path, uid, key and value. '
            . 'replace_text is the easiest edit: pass search+replace (replaces your exact string across all editable '
            . 'leaves) or a "replacements" array of {path,value} using paths from get. '
            . 'set_content writes a full JSON component tree. Writes target "both" draft and published by default so '
            . 'changes go live immediately (use target=draft to stage only). '
            . 'Content is a nested tree of Hyvä components; visible text lives under keys like label/value/text/html.';
    }

    public function getInputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'action' => [
                    'type'        => 'string',
                    'enum'        => ['list', 'get', 'replace_text', 'set_content', 'set_liveview_enabled'],
                    'description' => 'Operation to perform.',
                    'default'     => 'get',
                ],
                'entity_type' => [
                    'type'        => 'string',
                    'enum'        => ['block', 'page'],
                    'description' => 'Whether the target is a CMS block or a CMS page.',
                    'default'     => 'block',
                ],
                'entity_id' => [
                    'type'        => 'integer',
                    'description' => 'Native CMS block_id / page_id.',
                ],
                'identifier' => [
                    'type'        => 'string',
                    'description' => 'Native CMS block/page identifier (alternative to entity_id).',
                ],
                'search' => [
                    'type'        => 'string',
                    'description' => 'For replace_text: exact substring to find; replaced across all editable text leaves '
                        . '(labels, values, headings, html, etc.). Because the match is on your specific string, '
                        . 'unrelated fields are untouched.',
                ],
                'replace' => [
                    'type'        => 'string',
                    'description' => 'For replace_text: replacement string for "search".',
                ],
                'replacements' => [
                    'type'        => 'array',
                    'description' => 'For replace_text: precise per-leaf edits, using the "path" values returned by get.',
                    'items'       => [
                        'type'       => 'object',
                        'properties' => [
                            'path'  => ['type' => 'string', 'description' => 'Leaf path from get.editable_nodes[].path (e.g. content/<uid>/children/0/label).'],
                            'value' => ['type' => 'string', 'description' => 'New value for that leaf.'],
                        ],
                    ],
                ],
                'content' => [
                    'description' => 'For set_content: full JSON component tree, as an object or a JSON string.',
                ],
                'target' => [
                    'type'        => 'string',
                    'enum'        => ['draft', 'published', 'both'],
                    'description' => 'Which copy to write (default "both" — published makes it live).',
                    'default'     => 'both',
                ],
                'enabled' => [
                    'type'        => 'boolean',
                    'description' => 'For set_liveview_enabled: enable/disable liveview rendering for this entity.',
                ],
                'include_raw' => [
                    'type'        => 'boolean',
                    'description' => 'For get: also return the full published/draft JSON trees (large). Default false — '
                        . 'editable_nodes is usually enough to edit.',
                ],
            ],
            'required' => [],
        ];
    }

    public function execute(array $arguments): array
    {
        if (!$this->moduleManager->isEnabled(self::HYVA_MODULE)) {
            return $this->error('Hyvä CMS (Hyva_CmsMagento) is not installed/enabled; this tool is unavailable on this store.');
        }

        if ($deny = $this->requireAnyResource('Magento_Backend::content')) {
            return $deny;
        }

        $action = $arguments['action'] ?? 'get';

        try {
            return match ($action) {
                'list'                 => $this->listCompanions($arguments),
                'get'                  => $this->getCompanion($arguments),
                'replace_text'         => $this->replaceText($arguments),
                'set_content'          => $this->setContent($arguments),
                'set_liveview_enabled' => $this->setLiveviewEnabled($arguments),
                default                => $this->error(sprintf('Unknown action "%s".', $action)),
            };
        } catch (\Throwable $e) {
            return $this->error('Hyvä CMS operation failed: ' . $e->getMessage());
        }
    }

    private function listCompanions(array $arguments): array
    {
        $type = $this->entityType($arguments);
        $repo = $this->hyvaRepository($type);

        $result = $repo->getList($this->searchCriteriaBuilder->create());

        $items = [];
        foreach ($result->getItems() as $companion) {
            $cmsId = (int)($type === 'page' ? $companion->getCmsPageId() : $companion->getCmsBlockId());
            $items[] = [
                'hyva_id'          => (int)$companion->getId(),
                'cms_' . $type . '_id' => $cmsId,
                'identifier'       => $this->nativeIdentifier($type, $cmsId),
                'liveview_enabled' => (bool)$companion->isLiveviewEnabled(),
            ];
        }

        return $this->success(['entity_type' => $type, 'total_count' => $result->getTotalCount(), 'items' => $items]);
    }

    private function getCompanion(array $arguments): array
    {
        $type  = $this->entityType($arguments);
        $cmsId = $this->resolveNativeId($type, $arguments);
        if ($cmsId === null) {
            return $this->error('Provide "entity_id" or "identifier" to locate the native CMS ' . $type . '.');
        }

        $companion = $this->getHyvaCompanion($type, $cmsId);
        if ($companion === null) {
            return $this->success([
                'entity_type'       => $type,
                'cms_' . $type . '_id' => $cmsId,
                'identifier'        => $this->nativeIdentifier($type, $cmsId),
                'has_hyva_liveview' => false,
                'note'              => 'No Hyvä liveview companion exists for this ' . $type
                    . '. The storefront renders the native content; edit it with the native CMS tool, '
                    . 'or use set_content here to create a liveview companion.',
            ]);
        }

        $published = $this->decodeContent($companion->getPublishedContent());
        $draft     = $this->decodeContent($companion->getDraftContent());

        [$pubNodes, $pubTruncated] = $this->collectEditableNodes($published);
        [$draftNodes, $draftTruncated] = $this->collectEditableNodes($draft);

        $response = [
            'entity_type'          => $type,
            'cms_' . $type . '_id' => $cmsId,
            'identifier'           => $this->nativeIdentifier($type, $cmsId),
            'has_hyva_liveview'    => true,
            'liveview_enabled'     => (bool)$companion->isLiveviewEnabled(),
            'editable_nodes'       => $pubNodes,
            'editable_nodes_truncated' => $pubTruncated,
            'draft_editable_nodes' => $draftNodes,
            'draft_editable_nodes_truncated' => $draftTruncated,
            'hint'                 => 'Edit visible text with replace_text: pass search+replace, or replacements '
                . '[{path,value}] using editable_nodes[].path. Writes go live (target=both) by default. '
                . 'Pass include_raw=true to also receive the full JSON trees (large).',
        ];

        // The full JSON trees are large (tens of KB); only include on request.
        if (!empty($arguments['include_raw'])) {
            $response['published_content'] = $published;
            $response['draft_content']     = $draft;
        }

        return $this->success($response);
    }

    private function replaceText(array $arguments): array
    {
        $type  = $this->entityType($arguments);
        $cmsId = $this->resolveNativeId($type, $arguments);
        if ($cmsId === null) {
            return $this->error('Provide "entity_id" or "identifier".');
        }

        $companion = $this->getHyvaCompanion($type, $cmsId);
        if ($companion === null) {
            return $this->error('No Hyvä liveview companion exists for this ' . $type . '; nothing to edit.');
        }

        $hasSearch = array_key_exists('search', $arguments) && $arguments['search'] !== '';

        $pathReplacements = [];
        if (!empty($arguments['replacements']) && is_array($arguments['replacements'])) {
            foreach ($arguments['replacements'] as $r) {
                if (isset($r['path']) && array_key_exists('value', $r)) {
                    $pathReplacements[] = ['keys' => $this->pathToKeys($r['path']), 'value' => (string)$r['value']];
                }
            }
        }

        if (!$hasSearch && $pathReplacements === []) {
            return $this->error('Provide either "search"+"replace" or a non-empty "replacements" array of {path,value}.');
        }

        $target = $arguments['target'] ?? 'both';
        $counts = [];

        foreach ($this->targetColumns($target) as $column) {
            $content = $this->decodeContent($this->companionColumn($companion, $column));
            if ($content === null) {
                continue;
            }
            $changes = 0;

            if ($hasSearch) {
                $this->replaceInLeaves($content, (string)$arguments['search'], (string)($arguments['replace'] ?? ''), $changes);
            }
            foreach ($pathReplacements as $pr) {
                if ($this->setByPath($content, $pr['keys'], $pr['value'])) {
                    $changes++;
                }
            }

            $companion->setData($column, $this->json->serialize($content));
            $counts[$column] = $changes;
        }

        $this->hyvaRepository($type)->save($companion);

        return $this->success([
            'message'            => 'Text replaced in Hyvä liveview content.',
            'entity_type'        => $type,
            'cms_' . $type . '_id'  => $cmsId,
            'identifier'         => $this->nativeIdentifier($type, $cmsId),
            'changes_per_target' => $counts,
            'note'               => in_array('published_content', $this->targetColumns($target), true)
                ? 'Published content updated — changes are live.'
                : 'Only draft updated — publish (target=both/published) to make it live.',
        ]);
    }

    private function setContent(array $arguments): array
    {
        $type  = $this->entityType($arguments);
        $cmsId = $this->resolveNativeId($type, $arguments);
        if ($cmsId === null) {
            return $this->error('Provide "entity_id" or "identifier".');
        }
        if (!array_key_exists('content', $arguments)) {
            return $this->error('"content" (JSON component tree, object or string) is required.');
        }

        $tree = $this->normalizeContent($arguments['content']);
        if ($tree === null) {
            return $this->error('"content" is not valid JSON / not an object.');
        }
        $serialized = $this->json->serialize($tree);

        $companion = $this->getHyvaCompanion($type, $cmsId);
        $created   = false;
        if ($companion === null) {
            $companion = $this->newCompanion($type, $cmsId);
            $created   = true;
        }

        foreach ($this->targetColumns($arguments['target'] ?? 'both') as $column) {
            $companion->setData($column, $serialized);
        }
        // A fresh companion must have liveview turned on to render.
        if ($created) {
            $companion->setData('is_liveview_enabled', 1);
        }

        $this->hyvaRepository($type)->save($companion);

        return $this->success([
            'message'           => $created ? 'Hyvä liveview companion created and content set.' : 'Hyvä liveview content set.',
            'entity_type'       => $type,
            'cms_' . $type . '_id' => $cmsId,
            'identifier'        => $this->nativeIdentifier($type, $cmsId),
            'liveview_enabled'  => (bool)$companion->isLiveviewEnabled(),
        ]);
    }

    private function setLiveviewEnabled(array $arguments): array
    {
        $type  = $this->entityType($arguments);
        $cmsId = $this->resolveNativeId($type, $arguments);
        if ($cmsId === null) {
            return $this->error('Provide "entity_id" or "identifier".');
        }
        if (!array_key_exists('enabled', $arguments)) {
            return $this->error('"enabled" (boolean) is required.');
        }

        $companion = $this->getHyvaCompanion($type, $cmsId);
        if ($companion === null) {
            return $this->error('No Hyvä liveview companion exists for this ' . $type . '.');
        }

        $companion->setData('is_liveview_enabled', $arguments['enabled'] ? 1 : 0);
        $this->hyvaRepository($type)->save($companion);

        return $this->success([
            'message'          => 'Liveview flag updated.',
            'entity_type'      => $type,
            'cms_' . $type . '_id' => $cmsId,
            'liveview_enabled' => (bool)$companion->isLiveviewEnabled(),
        ]);
    }

    // --- Hyvä resolution ---------------------------------------------------

    private function entityType(array $arguments): string
    {
        return ($arguments['entity_type'] ?? 'block') === 'page' ? 'page' : 'block';
    }

    private function hyvaRepository(string $type): object
    {
        $class = $type === 'page'
            ? \Hyva\CmsMagento\Api\PageRepositoryInterface::class
            : \Hyva\CmsMagento\Api\BlockRepositoryInterface::class;

        return $this->objectManager->get($class);
    }

    private function getHyvaCompanion(string $type, int $cmsId): ?object
    {
        $repo = $this->hyvaRepository($type);

        return $type === 'page' ? $repo->getByCmsPageId($cmsId) : $repo->getByCmsBlockId($cmsId);
    }

    private function newCompanion(string $type, int $cmsId): object
    {
        $factoryClass = $type === 'page'
            ? \Hyva\CmsMagento\Api\Data\PageInterfaceFactory::class
            : \Hyva\CmsMagento\Api\Data\BlockInterfaceFactory::class;

        $companion = $this->objectManager->get($factoryClass)->create();
        $companion->setData($type === 'page' ? 'cms_page_id' : 'cms_block_id', $cmsId);

        return $companion;
    }

    private function companionColumn(object $companion, string $column): ?string
    {
        $value = $companion->getData($column);

        return $value === null ? null : (string)$value;
    }

    private function resolveNativeId(string $type, array $arguments): ?int
    {
        if (!empty($arguments['entity_id'])) {
            return (int)$arguments['entity_id'];
        }
        if (empty($arguments['identifier'])) {
            return null;
        }

        $this->searchCriteriaBuilder->addFilter('identifier', $arguments['identifier']);
        $criteria = $this->searchCriteriaBuilder->create();

        $repo  = $type === 'page' ? $this->cmsPageRepository : $this->cmsBlockRepository;
        $items = $repo->getList($criteria)->getItems();
        $item  = reset($items);

        return $item ? (int)$item->getId() : null;
    }

    private function nativeIdentifier(string $type, int $cmsId): ?string
    {
        try {
            $repo = $type === 'page' ? $this->cmsPageRepository : $this->cmsBlockRepository;

            return $repo->getById($cmsId)->getIdentifier();
        } catch (\Throwable $e) {
            return null;
        }
    }

    // --- content helpers ---------------------------------------------------

    /**
     * @return string[]
     */
    private function targetColumns(string $target): array
    {
        return match ($target) {
            'draft'     => ['draft_content'],
            'published' => ['published_content'],
            default     => ['draft_content', 'published_content'],
        };
    }

    private function decodeContent(?string $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        try {
            $decoded = $this->json->unserialize($raw);

            return is_array($decoded) ? $decoded : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function normalizeContent(mixed $content): ?array
    {
        if (is_array($content)) {
            return $content;
        }
        if (is_string($content) && $content !== '') {
            try {
                $decoded = $this->json->unserialize($content);

                return is_array($decoded) ? $decoded : null;
            } catch (\Throwable $e) {
                return null;
            }
        }

        return null;
    }

    /**
     * Keys that are structural/metadata, not editable storefront text. Every other
     * string leaf (label, value, text, html, title, description, …) is treated as
     * editable — matching how Hyvä components spread visible text across keys.
     */
    private const STRUCTURAL_KEYS = [
        'uid', 'component', 'componentPath', 'contentType', 'contentId',
        'type', 'id', 'src', 'version', 'open_in_new_tab', 'preview_url_key',
    ];

    /**
     * Sub-trees that hold editor/media metadata (e.g. the image-picker info panel:
     * dimensions, file size, timestamps), never storefront content. Pruned from
     * the editable_nodes listing so real text is not buried.
     */
    private const METADATA_CONTAINERS = ['imageOptions', 'details', 'preview', 'history', 'styles'];

    private const MAX_NODES = 600;

    private function isEditableKey(string $key): bool
    {
        return !in_array($key, self::STRUCTURAL_KEYS, true);
    }

    /**
     * Flatten a content tree into editable string leaves, each addressable by a
     * "path". Tracks the nearest ancestor uid for context.
     *
     * @return array{0: array<int,array<string,string>>, 1: bool} [nodes, truncated]
     */
    private function collectEditableNodes(?array $data): array
    {
        if ($data === null) {
            return [[], false];
        }

        $nodes     = [];
        $truncated = false;

        $walk = function (array $node, array $path, ?string $uid) use (&$walk, &$nodes, &$truncated) {
            $currentUid = (isset($node['uid']) && is_string($node['uid'])) ? $node['uid'] : $uid;

            foreach ($node as $key => $value) {
                $childPath = array_merge($path, [(string)$key]);

                if (is_string($value) && $this->isEditableKey((string)$key) && $value !== '') {
                    if (count($nodes) >= self::MAX_NODES) {
                        $truncated = true;

                        return;
                    }
                    $nodes[] = [
                        'path'  => implode('/', $childPath),
                        'uid'   => (string)($currentUid ?? ''),
                        'key'   => (string)$key,
                        'value' => mb_strlen($value) > 200 ? mb_substr($value, 0, 200) . '…' : $value,
                    ];
                } elseif (is_array($value)) {
                    if (in_array((string)$key, self::METADATA_CONTAINERS, true)) {
                        continue; // prune editor/media metadata sub-trees
                    }
                    $walk($value, $childPath, $currentUid);
                }
            }
        };

        $walk($data, [], null);

        return [$nodes, $truncated];
    }

    /**
     * Replace $search with $replace in every editable string leaf (mutating).
     */
    private function replaceInLeaves(array &$data, string $search, string $replace, int &$count): void
    {
        if ($search === '') {
            return;
        }

        foreach ($data as $key => &$value) {
            if (is_string($value) && $this->isEditableKey((string)$key)) {
                if (str_contains($value, $search)) {
                    $new = str_replace($search, $replace, $value);
                    if ($new !== $value) {
                        $value = $new;
                        $count++;
                    }
                }
            } elseif (is_array($value)) {
                $this->replaceInLeaves($value, $search, $replace, $count);
            }
        }
        unset($value);
    }

    /**
     * @param mixed $path string ("a/b/0/label") or array of keys
     * @return string[]
     */
    private function pathToKeys($path): array
    {
        if (is_array($path)) {
            return array_map('strval', $path);
        }

        return array_values(array_filter(explode('/', (string)$path), static fn($k) => $k !== ''));
    }

    /**
     * @param string[] $keys
     */
    private function setByPath(array &$data, array $keys, string $value): bool
    {
        if ($keys === []) {
            return false;
        }

        $key = array_shift($keys);
        if (!array_key_exists($key, $data)) {
            if (is_numeric($key) && array_key_exists((int)$key, $data)) {
                $key = (int)$key;
            } else {
                return false;
            }
        }

        if ($keys === []) {
            $data[$key] = $value;

            return true;
        }

        if (!is_array($data[$key])) {
            return false;
        }

        return $this->setByPath($data[$key], $keys, $value);
    }
}
