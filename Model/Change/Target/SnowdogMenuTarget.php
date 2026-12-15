<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Scandiweb\Mcp\Model\Content\SnowdogMenu;
use Scandiweb\Mcp\Model\Change\TargetInterface;

/**
 * A Snowdog menu's own fields. Disabling a menu (is_active false) hides it everywhere; that is the reversible
 * alternative to deleting it, which is not offered.
 */
class SnowdogMenuTarget implements TargetInterface
{
    public const TYPE = 'snowdog_menu';
    private const FIELDS = ['title' => 'string', 'css_class' => 'text', 'is_active' => 'bool'];

    public function __construct(private readonly SnowdogMenu $snowdog)
    {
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
        $menu = $this->snowdog->menu((int)$ref);
        return [
            'label' => sprintf('Menu "%s" (%s, #%d)', $menu->getTitle(), $menu->getIdentifier(), $menu->getId()),
            'values' => ['title' => $menu->getTitle(), 'css_class' => $menu->getCssClass(), 'is_active' => (bool)$menu->getIsActive()],
        ];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $menu = $this->snowdog->menu((int)$ref);
        foreach ($values as $field => $value) {
            $menu->setData($field, is_bool($value) ? (int)$value : $value);
        }
        $this->snowdog->menuRepository()->save($menu);
        $this->snowdog->cleanCache((int)$ref);
    }
}
