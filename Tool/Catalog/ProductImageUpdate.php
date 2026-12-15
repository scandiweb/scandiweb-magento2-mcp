<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Catalog;

use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Catalog\Gallery;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\Target\ProductImageTarget;
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractProposeTool;

class ProductImageUpdate extends AbstractProposeTool implements RoleScopedToolInterface
{
    public function __construct(
        ChangeService $changes,
        TargetPool $targets,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly ProductImageTarget $target,
        private readonly Gallery $gallery
    ) {
        parent::__construct($changes, $targets, $userContext, $config);
    }

    public function toolName(): string
    {
        return 'catalog_product_image_update';
    }

    public function toolTitle(): string
    {
        return 'Propose an image label, position, visibility or role change';
    }

    public function aiGuidance(): string
    {
        return 'Proposes changes to one gallery image (entry_id from images[].id in catalog_product_get), in All Store Views: label (alt text), '
            . 'position, hidden, make it the base / small / thumbnail / swatch image (roles), or take roles off it (remove_roles). '
            . 'Nothing changes until a human approves; Revert puts the old values back, roles included.';
    }

    protected function targetType(): string
    {
        return ProductImageTarget::TYPE;
    }

    protected function refSchema(): array
    {
        return ['sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64], 'entry_id' => ['type' => 'integer', 'minimum' => 1]];
    }

    protected function ref(array $arguments): string
    {
        return ProductImageTarget::ref($this->gallery->product((string)$arguments['sku'])['sku'], (int)$arguments['entry_id']);
    }

    protected function storeId(array $arguments): ?int
    {
        return null;
    }

    public function argumentsSchema(): array
    {
        $roles = ['type' => 'array', 'maxItems' => 4, 'items' => ['type' => 'string', 'enum' => array_keys(Gallery::ROLES)]];
        return [
            'type' => 'object',
            'properties' => $this->refSchema() + [
                'label' => ['type' => 'string', 'maxLength' => 255],
                'position' => ['type' => 'integer', 'minimum' => 0],
                'hidden' => ['type' => 'boolean'],
                'roles' => $roles + ['description' => 'Give these roles to this image.'],
                'remove_roles' => $roles + ['description' => 'Take these roles off this image (the product then has no image in that role).'],
                'reason' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why, in one sentence. Shown to the approving admin.'],
            ],
            'required' => ['sku', 'entry_id'],
            'additionalProperties' => false,
        ];
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $current = $this->target->load($this->ref($arguments), null);
        $file = $current['file'];
        $changes = array_intersect_key($arguments, ['label' => 1, 'position' => 1, 'hidden' => 1]);
        $available = $this->gallery->roleAttributes();
        foreach (['roles' => $file, 'remove_roles' => null] as $key => $value) {
            foreach ((array)($arguments[$key] ?? []) as $role) {
                $code = Gallery::ROLES[$role];
                if (!in_array($code, $available, true)) {
                    throw new LocalizedException(__('This store has no %1 role.', $role));
                }
                if ($value === null && $current['values'][$code] !== $file) {
                    throw new LocalizedException(__('This image is not the %1 image, so that role cannot be taken off it.', $role));
                }
                if (array_key_exists($code, $changes)) {
                    throw new LocalizedException(__('Role %1 is both given and removed.', $role));
                }
                $changes[$code] = $value;
            }
        }
        $arguments['changes'] = $changes;
        return parent::invoke($arguments);
    }
}
