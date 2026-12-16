<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Content;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\View\Design\Theme\ThemeProviderInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Hyvä compiles only the Tailwind classes its templates use, so a class written into CMS content that the theme's
 * styles.css does not contain is silently ignored. This lists those classes so the approver is told.
 * Without a deployed Tailwind stylesheet (not Hyvä, or static content not deployed) it says nothing.
 */
class ThemeCss
{
    private ?string $css = null;

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager,
        private readonly ThemeProviderInterface $themeProvider,
        private readonly Filesystem $filesystem
    ) {
    }

    /** @return string[] classes in the HTML that the storefront stylesheet does not define */
    public function missingClasses(string $html): array
    {
        $css = $this->css ??= $this->stylesheet();
        if ($css === '' || !preg_match_all('/\bclass\s*=\s*(["\'])(.*?)\1/is', $html, $m)) {
            return [];
        }
        $missing = [];
        foreach ($m[2] as $list) {
            foreach (preg_split('/\s+/', trim($list)) ?: [] as $class) {
                if ($class !== '' && !isset($missing[$class]) && !self::defines($css, $class)) {
                    $missing[$class] = $class;
                }
            }
        }
        return array_values($missing);
    }

    public function warning(string $field, string $html): ?string
    {
        $missing = $this->missingClasses($html);
        return $missing ? sprintf('%s uses classes the storefront theme does not include, so they have no effect: %s. Use classes the theme already uses, or ask a developer to add them to the Tailwind build.',
            $field, implode(', ', array_slice($missing, 0, 20))) : null;
    }

    public static function defines(string $css, string $class): bool
    {
        $escaped = preg_replace('/([^a-zA-Z0-9_-])/', '\\\\$1', $class);
        return (bool)preg_match('/\.' . preg_quote((string)$escaped, '/') . '(?![a-zA-Z0-9_\\\\-])/', $css);
    }

    /** The default store view's compiled Tailwind stylesheet, or '' when there is none. */
    private function stylesheet(): string
    {
        try {
            $store = $this->storeManager->getDefaultStoreView();
            $themeId = (int)$this->scopeConfig->getValue('design/theme/theme_id', ScopeInterface::SCOPE_STORE, $store?->getId());
            $theme = $themeId ? $this->themeProvider->getThemeById($themeId) : null;
            if (!$theme || !$theme->getThemePath()) {
                return '';
            }
            $locale = (string)$this->scopeConfig->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $store?->getId());
            $path = sprintf('frontend/%s/%s/css/styles.css', $theme->getThemePath(), $locale ?: 'en_US');
            $dir = $this->filesystem->getDirectoryRead(DirectoryList::STATIC_VIEW);
            if (!$dir->isFile($path)) {
                return '';
            }
            $css = (string)$dir->readFile($path);
            return str_contains($css, '--tw-') ? $css : '';
        } catch (\Throwable) {
            return '';
        }
    }
}
