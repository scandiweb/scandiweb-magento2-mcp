<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Plugin;

use Magento\Framework\Acl\AclResource\ProviderInterface as AclResourceProvider;
use Scandiweb\Mcp\Model\ToolPool;

/**
 * Injects each MCP tool as an ACL resource (Scandiweb_Mcp::tools_<name>) under the
 * "MCP Tools" node, grouped vendor → module, so admins can grant tools per role.
 */
class AddToolsToAclPlugin
{
    private const ACL_PREFIX      = 'Scandiweb_Mcp::tools_';
    private const TOOLS_PARENT_ID = 'Scandiweb_Mcp::tools';

    private ToolPool $toolPool;

    public function __construct(ToolPool $toolPool)
    {
        $this->toolPool = $toolPool;
    }

    public function afterGetAclResources(AclResourceProvider $subject, array $result): array
    {
        return empty($result) ? $result : $this->injectToolResources($result);
    }

    private function injectToolResources(array $tree): array
    {
        foreach ($tree as $index => $node) {
            if (($node['id'] ?? null) === self::TOOLS_PARENT_ID) {
                $tree[$index]['children'] = $this->buildToolTree();

                return $tree;
            }
            if (!empty($node['children'])) {
                $updated = $this->injectToolResources($node['children']);
                if ($updated !== $node['children']) {
                    $tree[$index]['children'] = $updated;

                    return $tree;
                }
            }
        }

        return $tree;
    }

    private function buildToolTree(): array
    {
        $groups = [];
        foreach ($this->toolPool->getTools() as $tool) {
            $parts = explode('_', $tool->getName());
            if (count($parts) < 3) {
                continue;
            }
            [$groupKey, $categoryKey] = $parts;
            $groups[$groupKey]['label']                          = ucfirst($groupKey);
            $groups[$groupKey]['categories'][$categoryKey]['label'] = ucfirst($categoryKey);
            $groups[$groupKey]['categories'][$categoryKey]['tools'][] = [
                'id'    => self::ACL_PREFIX . $tool->getName(),
                'title' => $tool->getTitle(),
            ];
        }

        $tree      = [];
        $sortOrder = 10;
        foreach ($groups as $groupKey => $group) {
            $groupNode = ['id' => self::ACL_PREFIX . $groupKey, 'title' => $group['label'], 'sortOrder' => $sortOrder, 'children' => []];
            $catSort   = 10;
            foreach ($group['categories'] as $categoryKey => $category) {
                $catNode  = ['id' => self::ACL_PREFIX . $groupKey . '_' . $categoryKey, 'title' => $category['label'], 'sortOrder' => $catSort, 'children' => []];
                $toolSort = 10;
                foreach ($category['tools'] as $toolData) {
                    $catNode['children'][] = ['id' => $toolData['id'], 'title' => $toolData['title'], 'sortOrder' => $toolSort, 'children' => []];
                    $toolSort += 10;
                }
                $groupNode['children'][] = $catNode;
                $catSort += 10;
            }
            $tree[] = $groupNode;
            $sortOrder += 10;
        }

        return $tree;
    }
}
