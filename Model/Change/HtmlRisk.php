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
 */
class HtmlRisk
{
    private const PATTERNS = [
        '/<\s*script\b/i' => 'a <script> tag',
        '/<\s*iframe\b/i' => 'an <iframe>',
        '/<\s*(object|embed)\b/i' => 'an <object>/<embed> tag',
        '/\son[a-z]+\s*=/i' => 'an inline event handler (on...=)',
        '/javascript\s*:/i' => 'a javascript: link',
        '/<\s*form\b/i' => 'a <form>',
        '/<\s*meta\b[^>]*http-equiv/i' => 'a <meta http-equiv> redirect',
    ];

    /**
     * @return string[] what was found in $after but not already in $before
     */
    public static function scan(?string $after, ?string $before = null): array
    {
        $found = [];
        foreach (self::PATTERNS as $pattern => $label) {
            if ($after !== null && preg_match_all($pattern, $after) > ($before !== null ? preg_match_all($pattern, $before) : 0)) {
                $found[] = $label;
            }
        }
        return $found;
    }
}
