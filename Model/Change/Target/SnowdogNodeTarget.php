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
use Scandiweb\Mcp\Model\Change\CheckingTargetInterface;
use Scandiweb\Mcp\Model\Change\ValidatingTargetInterface;
use Scandiweb\Mcp\Model\Content\SnowdogMenu;
use Scandiweb\Mcp\Model\Content\SnowdogNodeContent;

/**
 * One Snowdog menu node (menu item). parent_id 0 = top level; changing it moves the node with its subtree
 * (levels are kept consistent), position orders it among its siblings. content is checked and stored the way the
 * node's type needs it (SnowdogNodeContent).
 */
class SnowdogNodeTarget implements CheckingTargetInterface, ValidatingTargetInterface
{
    public const TYPE = 'snowdog_node';
    private const FIELDS = ['title' => 'string', 'content' => 'text', 'classes' => 'text', 'target' => 'bool', 'is_active' => 'bool',
        'position' => 'number', 'parent_id' => 'number'];

    /** The node of the last load(): validateValue() and check() run right after it in ChangeService::propose(). */
    private ?object $loaded = null;

    public function __construct(
        private readonly SnowdogMenu $snowdog,
        private readonly SnowdogNodeContent $content
    ) {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return SnowdogMenu::ACL;
    }

    public function getFields(): array
    {
        return self::FIELDS;
    }

    public function load(string $ref, ?int $storeId): array
    {
        $node = $this->snowdog->node((int)$ref);
        $this->loaded = $node;
        return [
            'label' => sprintf('Menu node "%s" (#%d, menu #%d)', $node->getTitle(), $node->getId(), $node->getMenuId()),
            'values' => [
                'title' => $node->getTitle(),
                'content' => $node->getContent(),
                'classes' => $node->getClasses(),
                'target' => (bool)$node->getTarget(),
                'is_active' => (bool)$node->getIsActive(),
                'position' => (int)$node->getPosition(),
                'parent_id' => (int)$node->getParentId(),
            ],
        ];
    }

    public function validateValue(string $field, mixed $value): mixed
    {
        if ($field !== 'content' || $this->loaded === null) {
            return $value;
        }
        return $this->content->normalise((string)$this->loaded->getType(), $value);
    }

    public function check(array $resulting, array $changed): array
    {
        if (!isset($changed['parent_id']) || $this->loaded === null) {
            return [];
        }
        $parentId = (int)$resulting['parent_id'];
        $nodeId = (int)$this->loaded->getId();
        if ($parentId === 0) {
            return [];
        }
        $parent = $this->snowdog->node($parentId);
        if ((int)$parent->getMenuId() !== (int)$this->loaded->getMenuId()) {
            throw new LocalizedException(__('Node #%1 is in another menu.', $parentId));
        }
        if ($parentId === $nodeId || in_array($parentId, $this->snowdog->descendants((int)$this->loaded->getMenuId(), $nodeId), true)) {
            throw new LocalizedException(__('A node cannot be moved under itself or its own children.'));
        }
        return [];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $node = $this->snowdog->node((int)$ref);
        $menuId = (int)$node->getMenuId();
        $repository = $this->snowdog->nodeRepository();
        foreach ($values as $field => $value) {
            if ($field === 'parent_id') {
                continue;
            }
            $node->setData($field, is_bool($value) ? (int)$value : ($field === 'position' ? (int)$value : $value));
        }
        if (array_key_exists('parent_id', $values)) {
            $parentId = (int)$values['parent_id'];
            $level = $parentId ? (int)$this->snowdog->node($parentId)->getLevel() + 1 : 0;
            $delta = $level - (int)$node->getLevel();
            $node->setParentId($parentId ?: null)->setLevel($level);
            if ($delta !== 0) {
                foreach ($this->snowdog->descendants($menuId, (int)$node->getId()) as $childId) {
                    $child = $this->snowdog->node($childId);
                    $child->setLevel((int)$child->getLevel() + $delta);
                    $repository->save($child);
                }
            }
        }
        $repository->save($node);
        $this->snowdog->cleanCache($menuId);
    }
}
