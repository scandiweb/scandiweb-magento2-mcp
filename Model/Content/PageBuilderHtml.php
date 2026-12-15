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
 * Page Builder markup as Magento stores it: a <style> block of "#html-body [data-pb-style=X]" rules followed by
 * nested elements carrying data-content-type / data-element / data-pb-style. Detection, plain text, and the
 * warnings an approver needs when a new value would lose or break that structure.
 */
class PageBuilderHtml
{
    private const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];

    public static function isPageBuilder(?string $html): bool
    {
        return $html !== null && preg_match('/\sdata-(content-type|pb-style)\s*=/i', $html) === 1;
    }

    public static function plainText(?string $html): string
    {
        if ($html === null || $html === '') {
            return '';
        }
        $text = preg_replace('#<(style|script)\b[^>]*>.*?</\1\s*>#is', ' ', $html) ?? $html;
        $text = preg_replace('#<(br|/p|/div|/h[1-6]|/li|/tr)\b[^>]*>#i', "\n", $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[ \t\x{00A0}]+/u', ' ', $text) ?? $text;
        return trim(preg_replace('/\s*\n\s*/', "\n", $text) ?? $text);
    }

    public static function elementCount(?string $html): int
    {
        return $html === null ? 0 : (int)preg_match_all('/\sdata-content-type\s*=/i', $html);
    }

    /**
     * First unclosed or stray tag, or null when every non-void tag is closed in order.
     */
    public static function unbalancedTag(string $html): ?string
    {
        $html = preg_replace('#<!--.*?-->|<(style|script)\b[^>]*>.*?</\1\s*>#is', '', $html) ?? $html;
        preg_match_all('#<(/?)([a-zA-Z][a-zA-Z0-9-]*)\b[^>]*?(/?)>#', $html, $tags, PREG_SET_ORDER);
        $stack = [];
        foreach ($tags as [, $closing, $name, $selfClosing]) {
            $name = strtolower($name);
            if (in_array($name, self::VOID, true) || $selfClosing === '/') {
                continue;
            }
            if ($closing === '') {
                $stack[] = $name;
                continue;
            }
            if (!$stack || end($stack) !== $name) {
                return '</' . $name . '>';
            }
            array_pop($stack);
        }
        return $stack ? '<' . end($stack) . '>' : null;
    }

    /**
     * @param string|null $before the value the store shows now (for a store view that inherits: the All Store Views one)
     * @return string[]
     */
    public static function warnings(string $field, ?string $before, ?string $after, bool $beforeInherited = false): array
    {
        if (!self::isPageBuilder($before) || $after === null || trim($after) === '') {
            return [];
        }
        $source = $beforeInherited ? 'the Page Builder content this store view now shows from All Store Views' : 'Page Builder content';
        if (!self::isPageBuilder($after)) {
            return [strip_tags($after) === $after
                ? sprintf('%s: plain text replaces %s. The Page Builder layout (rows, columns, images, styling) will be dropped.', $field, $source)
                : sprintf('%s: HTML without Page Builder markup replaces %s. The layout and styling are dropped, and Page Builder in the admin will open it as one plain HTML block.', $field, $source)];
        }
        $warnings = [];
        if ($tag = self::unbalancedTag($after)) {
            $warnings[] = sprintf('%s: the new Page Builder HTML has unbalanced tags (first problem: %s). Page Builder and the storefront may show it broken.', $field, $tag);
        }
        $was = self::elementCount($before);
        $now = self::elementCount($after);
        if ($now < $was) {
            $warnings[] = sprintf('%s: %d of %d Page Builder elements (data-content-type) are gone. Check that nothing was removed by accident.', $field, $was - $now, $was);
        }
        if (preg_match('/\[data-pb-style=/', (string)$before) && !preg_match('/\[data-pb-style=/', $after) && preg_match('/\sdata-pb-style\s*=/', $after)) {
            $warnings[] = sprintf('%s: the <style> block with the Page Builder styles was removed, so rows and columns lose their spacing, backgrounds and alignment.', $field);
        }
        return $warnings;
    }
}
