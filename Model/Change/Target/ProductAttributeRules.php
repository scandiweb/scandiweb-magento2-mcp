<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;

/**
 * Decides which store-configured product attributes may really be written, and as what kind.
 */
class ProductAttributeRules
{
    /** Never writable, whatever the store config says. */
    private const BLOCKED = [
        'sku', 'type_id', 'attribute_set_id', 'has_options', 'required_options', 'options_container',
        'url_key', 'url_path', 'custom_layout', 'custom_layout_update', 'custom_layout_update_file', 'page_layout',
        'custom_design', 'custom_design_from', 'custom_design_to', 'image', 'small_image', 'thumbnail', 'swatch_image',
        'media_gallery', 'gallery', 'category_ids', 'quantity_and_stock_status', 'tax_class_id', 'msrp_display_actual_price_type',
        'links_purchased_separately', 'samples_title', 'links_title', 'price_type', 'sku_type', 'weight_type', 'price_view', 'shipment_type',
    ];

    private const KIND_BY_INPUT = [
        'text' => 'text',
        'textarea' => 'html',
        'texteditor' => 'html',
        'price' => 'price',
        'weight' => 'number',
        'boolean' => 'bool',
        'select' => 'option',
        'date' => 'date',
    ];

    /** @var array<string, array{kind: string, options: array<string, string>}|string> */
    private array $cache = [];

    public function __construct(private readonly ProductAttributeRepositoryInterface $attributeRepository)
    {
    }

    /**
     * @return array{kind: string, options: array<string, string>}|string definition, or the reason it is refused
     */
    public function resolve(string $code): array|string
    {
        return $this->cache[$code] ??= $this->lookup($code);
    }

    private function lookup(string $code): array|string
    {
        if (in_array($code, self::BLOCKED, true) || str_starts_with($code, 'custom_design') || str_starts_with($code, 'custom_layout')) {
            return 'system/design attribute';
        }
        try {
            $attribute = $this->attributeRepository->get($code);
        } catch (NoSuchEntityException) {
            return 'no such product attribute';
        }
        if ($attribute->getBackendType() === 'static') {
            return 'static attribute';
        }
        $kind = self::KIND_BY_INPUT[(string)$attribute->getFrontendInput()] ?? null;
        // A text field on a decimal/int column reads back as "5.000000"; compared as text, Revert would always see a conflict.
        if ($kind === 'text' && in_array($attribute->getBackendType(), ['decimal', 'int'], true)) {
            $kind = 'number';
        }
        if ($kind === null) {
            return 'unsupported input type ' . $attribute->getFrontendInput();
        }
        $options = [];
        if ($kind === 'option') {
            foreach ($attribute->getOptions() as $option) {
                if ((string)$option->getValue() !== '') {
                    $options[(string)$option->getValue()] = (string)$option->getLabel();
                }
            }
        }
        return ['kind' => $kind, 'options' => $options];
    }
}
