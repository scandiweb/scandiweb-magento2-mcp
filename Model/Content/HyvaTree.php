<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Content;

/**
 * Hyvä CMS liveview content is a JSON tree of components; visible text sits in string leaves under keys such as
 * label, value, text, html. Structural keys (uid, component, type, src, ...) and editor metadata sub-trees are not text.
 */
class HyvaTree
{
    private const STRUCTURAL = ['uid', 'component', 'componentPath', 'contentType', 'contentId', 'type', 'id', 'src', 'version',
        'open_in_new_tab', 'preview_url_key'];
    private const METADATA = ['imageOptions', 'details', 'preview', 'history', 'styles'];
    public const LEAF_CAP = 600;

    /**
     * @return array{0: array<int, array{path: string, uid: string, key: string, value: string}>, 1: bool} nodes, truncated
     */
    public static function editableNodes(?array $tree): array
    {
        $nodes = [];
        $truncated = false;
        if ($tree !== null) {
            self::walk($tree, [], '', $nodes, $truncated);
        }
        return [$nodes, $truncated];
    }

    private static function walk(array $node, array $path, string $uid, array &$nodes, bool &$truncated): void
    {
        $uid = isset($node['uid']) && is_string($node['uid']) ? $node['uid'] : $uid;
        foreach ($node as $key => $value) {
            $here = array_merge($path, [(string)$key]);
            if (is_string($value) && $value !== '' && !in_array((string)$key, self::STRUCTURAL, true)) {
                if (count($nodes) >= self::LEAF_CAP) {
                    $truncated = true;
                    return;
                }
                $nodes[] = ['path' => implode('/', $here), 'uid' => $uid, 'key' => (string)$key,
                    'value' => mb_strlen($value) > 200 ? mb_substr($value, 0, 200) . '…' : $value];
            } elseif (is_array($value) && !in_array((string)$key, self::METADATA, true)) {
                self::walk($value, $here, $uid, $nodes, $truncated);
            }
        }
    }

    /**
     * Replaces $search in every text leaf; returns how many leaves changed.
     */
    public static function replace(array &$tree, string $search, string $replace): int
    {
        if ($search === '') {
            return 0;
        }
        $count = 0;
        foreach ($tree as $key => &$value) {
            if (is_string($value) && !in_array((string)$key, self::STRUCTURAL, true) && str_contains($value, $search)) {
                $value = str_replace($search, $replace, $value);
                $count++;
            } elseif (is_array($value)) {
                $count += self::replace($value, $search, $replace);
            }
        }
        unset($value);
        return $count;
    }

    /**
     * Sets the text leaf at "a/b/0/label". Only existing text leaves can be set.
     */
    public static function set(array &$tree, string $path, string $value): bool
    {
        $keys = array_values(array_filter(explode('/', $path), fn($k) => $k !== ''));
        $node = &$tree;
        foreach ($keys as $i => $key) {
            if (!is_array($node)) {
                return false;
            }
            if (!array_key_exists($key, $node) && is_numeric($key) && array_key_exists((int)$key, $node)) {
                $key = (int)$key;
            }
            if (!array_key_exists($key, $node)) {
                return false;
            }
            if ($i === count($keys) - 1) {
                if (!is_string($node[$key]) || in_array((string)$key, self::STRUCTURAL, true)) {
                    return false;
                }
                $node[$key] = $value;
                return true;
            }
            $node = &$node[$key];
        }
        return false;
    }
}
