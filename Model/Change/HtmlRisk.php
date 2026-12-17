<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change;

/**
 * Flags active content in proposed HTML. An AI can be steered by text it read (prompt injection)
 * into adding scripts to pages that every customer loads, so the approver must see it.
 * Page Builder's "HTML Code" element stores its markup entity-encoded and Magento decodes it when rendering,
 * so a decoded copy is scanned too. Whole fragments are compared, so a changed script body or src counts as new, and so does
 * another copy of a fragment that was already there.
 */
class HtmlRisk
{
    private const PATTERNS = [
        '#<\s*script\b.*?(?:<\s*/\s*script\s*>|$)#is' => 'a <script> tag',
        '/<\s*iframe\b[^>]*>?/i' => 'an <iframe>',
        '/<\s*(object|embed)\b[^>]*>?/i' => 'an <object>/<embed> tag',
        '/\son[a-z]+\s*=\s*(?:"[^"]*"?|\'[^\']*\'?|[^\s>]*)/i' => 'an inline event handler (on...=)',
        '/javascript\s*:[^"\'>]*/i' => 'a javascript: link',
        '/<\s*form\b[^>]*>?/i' => 'a <form>',
        '/<\s*meta\b[^>]*http-equiv[^>]*>?/i' => 'a <meta http-equiv> redirect',
        '/\{\{\s*(block|widget|layout)\b[^}]*\}\}/i' => 'a Magento {{block}}/{{widget}}/{{layout}} directive (it can load any block class or template)',
        '/<\s*base\b[^>]*>?/i' => 'a <base> tag (it changes where every link on the page goes)',
        '/<\s*link\b[^>]*>?/i' => 'a <link> tag (outside stylesheet or resource)',
        // Page Builder writes its own "#html-body [data-pb-style=…]" style block on every save; that one is not flagged.
        '/<\s*style\b[^>]*>(?!\s*#html-body\s*\[data-pb-style).*?(?:<\s*\/\s*style\s*>|$)/is' => 'a <style> block',
    ];

    /**
     * @return string[] what was found in $after but not already in $before
     */
    public static function scan(?string $after, ?string $before = null): array
    {
        if ($after === null) {
            return [];
        }
        $found = [];
        foreach (self::PATTERNS as $pattern => $label) {
            $known = $before !== null ? self::fragments($pattern, $before) : [];
            foreach (self::fragments($pattern, $after) as $fragment => $count) {
                if ($count > ($known[$fragment] ?? 0)) {
                    $found[] = $label;
                    break;
                }
            }
        }
        return $found;
    }

    /**
     * @return array<string, int> match (whitespace collapsed) => how often it occurs, in the text as stored or as
     * rendered (entities decoded), whichever is more
     */
    private static function fragments(string $pattern, string $html): array
    {
        $fragments = [];
        foreach (array_unique([$html, html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8')]) as $text) {
            preg_match_all($pattern, $text, $m);
            $counts = array_count_values(array_map(static fn(string $f): string => (string)preg_replace('/\s+/', ' ', trim($f)), $m[0]));
            foreach ($counts as $fragment => $count) {
                $fragments[$fragment] = max($count, $fragments[$fragment] ?? 0);
            }
        }
        return $fragments;
    }
}
