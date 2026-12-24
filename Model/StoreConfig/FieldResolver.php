<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\StoreConfig;

use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Config\Model\Config\Structure;
use Magento\Config\Model\Config\Structure\Element\AbstractComposite;
use Magento\Config\Model\Config\Structure\Element\Field;
use Magento\Config\Model\Config\TypePool;
use Magento\Framework\App\Config\ScopeCodeResolver;

/**
 * What a config path is (from system.xml) and whether the AI may read or change it.
 */
class FieldResolver
{
    private const BLOCKED_SECTIONS = ['scandiweb_mcp', 'admin', 'web', 'dev', 'system', 'oauth', 'webapi', 'twofactorauth', 'crontab', 'cron', 'security',
        'trans_email', 'contact', 'smtp'];
    /** Page choices inside a blocked section; the rest of "web" (URLs, cookies, HTTPS) stays closed. */
    private const WRITABLE_IN_BLOCKED = ['web/default/cms_home_page', 'web/default/cms_no_route', 'web/default/cms_no_cookies',
        'web/default/show_cms_breadcrumbs'];
    /** In payment and shipping sections only these fields: where money goes (bank details, gateway mode, URLs) stays in the admin. */
    private const MONEY_SECTIONS = ['payment', 'carriers'];
    private const MONEY_WRITABLE_FIELDS = ['title', 'name', 'active', 'sort_order', 'min_order_total', 'max_order_total', 'price', 'handling_fee',
        'free_shipping_subtotal', 'showmethod', 'specificerrmsg'];
    private const WRITABLE_TYPES = ['select', 'text', 'textarea'];

    /**
     * @param Structure $structure built from system.xml of the adminhtml scope (see di.xml), whatever area we run in
     */
    public function __construct(
        private readonly Structure $structure,
        private readonly TypePool $typePool,
        private readonly SettingChecker $settingChecker,
        private readonly ScopeCodeResolver $scopeCodes
    ) {
    }

    /**
     * A value set in app/etc/env.php, config.php or an environment variable wins over the database, as in the admin
     * (the field is greyed out there).
     */
    public function lockedReason(string $path, string $scope, int $scopeId): ?string
    {
        $code = $scope === 'default' ? null : (string)$this->scopeCodes->resolve($scope, $scopeId);
        return $this->settingChecker->isReadOnly($path, $scope, $code)
            ? 'Locked in app/etc/env.php, app/etc/config.php or an environment variable; a change here would have no effect.'
            : null;
    }

    /**
     * @return array{path: string, label: string, section: string, resource: ?string, type: string, sensitive: bool,
     *               writable: bool, why_not: ?string, options: array<string, string>, scopes: string[]}|null
     */
    public function resolve(string $path): ?array
    {
        $path = trim($path, '/');
        if (substr_count($path, '/') !== 2) {
            return null;
        }
        $element = $this->structure->getElementByConfigPath($path);
        if (!$element instanceof Field) {
            return null;
        }
        $section = explode('/', $path)[0];
        $sectionElement = $this->structure->getElement($section);
        $type = (string)$element->getType();
        $sensitive = $this->typePool->isPresent($path, TypePool::TYPE_SENSITIVE)
            || in_array($type, ['obscure', 'password'], true)
            || ($element->hasBackendModel() && str_contains((string)$element->getData()['backend_model'], 'Encrypted'))
            || (bool)preg_match('/pass(word)?|secret|token|api_?key|private_?key|signature/i', $path);

        $whyNot = null;
        $field = explode('/', $path)[2];
        if (!in_array($path, self::WRITABLE_IN_BLOCKED, true)
            && (in_array($section, self::BLOCKED_SECTIONS, true) || preg_match('/smtp|mailer/i', $section))) {
            $whyNot = 'This section is never changeable through the AI connector.';
        } elseif ($section === 'design') {
            // Magento keeps these in Content → Design → Configuration (design config grid), not in Stores → Configuration.
            $whyNot = 'Design settings (robots, page title, theme, header and footer) are changed in Content → Design → Configuration, not through the AI connector.';
        } elseif (in_array($section, self::MONEY_SECTIONS, true) && !in_array($field, self::MONEY_WRITABLE_FIELDS, true)) {
            $whyNot = 'Payment and shipping settings that decide where money goes (instructions, payee, account, gateway mode, URLs) are changed in the admin only.';
        } elseif (preg_match('/(^|_)copy_(to|method)$|(^|_)(recipient|sender)_?email$|^identity$/', $field)) {
            $whyNot = 'Who receives store emails is changed in the admin only.';
        } elseif ($sensitive) {
            $whyNot = 'Secret or sensitive setting.';
        } elseif (!in_array($type, self::WRITABLE_TYPES, true)) {
            $whyNot = 'Field type ' . $type . ' is not supported.';
        } elseif ($element->hasBackendModel()) {
            $whyNot = 'This setting has its own save logic; change it in the admin.';
        }

        $options = [];
        if ($type === 'select') {
            foreach ((array)$element->getOptions() as $option) {
                if (is_array($option) && isset($option['value']) && !is_array($option['value'])) {
                    $options[(string)$option['value']] = (string)($option['label'] ?? $option['value']);
                }
            }
        }
        $data = $element->getData();
        $scopes = array_keys(array_filter([
            'default' => !empty($data['showInDefault']),
            'websites' => !empty($data['showInWebsite']),
            'stores' => !empty($data['showInStore']),
        ]));
        return [
            'path' => $path,
            'label' => trim((string)$element->getLabel()),
            'section' => $section,
            'resource' => $sectionElement ? ($sectionElement->getAttribute('resource') ?: null) : null,
            'type' => $type,
            'sensitive' => $sensitive,
            'writable' => $whyNot === null,
            'why_not' => $whyNot,
            'options' => $options,
            'scopes' => $scopes,
        ];
    }

    /**
     * @return string[] config paths under a section (or section/group)
     */
    public function pathsUnder(string $prefix): array
    {
        $parts = explode('/', trim($prefix, '/'));
        $section = $this->structure->getElement($parts[0]);
        if (!$section instanceof AbstractComposite) {
            return [];
        }
        $paths = [];
        foreach ($section->getChildren() as $group) {
            if (!$group instanceof AbstractComposite || (isset($parts[1]) && $group->getId() !== $parts[1])) {
                continue;
            }
            foreach ($group->getChildren() as $field) {
                if ($field instanceof Field) {
                    $paths[] = $field->getConfigPath() ?: $field->getPath();
                }
            }
        }
        return array_values(array_unique(array_filter($paths, fn($p) => substr_count((string)$p, '/') === 2)));
    }
}
