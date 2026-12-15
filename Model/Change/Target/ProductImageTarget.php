<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Catalog\Gallery;
use Scandiweb\Mcp\Model\Change\TargetInterface;

/**
 * One gallery image ("SKU|entry id"): label, position, hidden, and the product's role attributes (image, small_image,
 * thumbnail, swatch_image), whose value is the file that has the role. Storing the file, not "this image has the role",
 * lets Revert give a role back to the image that had it before. All Store Views only.
 */
class ProductImageTarget implements TargetInterface
{
    public const TYPE = 'product_image';

    public function __construct(private readonly Gallery $gallery)
    {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return ProductCreateTarget::ACL;
    }

    public function getFields(): array
    {
        $fields = ['label' => 'text', 'position' => 'number', 'hidden' => 'bool'];
        foreach ($this->gallery->roleAttributes() as $code) {
            $fields[$code] = 'text';
        }
        return $fields;
    }

    public static function ref(string $sku, int $entryId): string
    {
        return $sku . '|' . $entryId;
    }

    public function load(string $ref, ?int $storeId): array
    {
        [$sku, $entryId] = $this->split($ref);
        $product = $this->gallery->product($sku);
        $entry = $this->gallery->entry($product['sku'], $entryId);
        $values = [
            'label' => $entry->getLabel(),
            'position' => (int)$entry->getPosition(),
            'hidden' => (bool)$entry->isDisabled(),
        ] + $this->gallery->roles($product['id']);
        return ['label' => sprintf('Image %s of SKU %s', $entry->getFile(), $product['sku']), 'values' => $values, 'file' => $entry->getFile()];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        [$sku, $entryId] = $this->split($ref);
        $product = $this->gallery->product($sku);
        $own = array_intersect_key($values, ['label' => 1, 'position' => 1, 'hidden' => 1]);
        if ($own) {
            $entry = $this->gallery->entry($product['sku'], $entryId);
            $data = [];
            if (array_key_exists('label', $own)) {
                $data['label'] = (string)$own['label'];
            }
            if (array_key_exists('position', $own)) {
                $data['position'] = (int)$own['position'];
            }
            if (array_key_exists('hidden', $own)) {
                $data['disabled'] = (int)(bool)$own['hidden'];
            }
            $this->gallery->update($product['sku'], (string)$entry->getFile(), $data);
        }
        $this->gallery->setRoles($product['id'], array_diff_key($values, $own));
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function split(string $ref): array
    {
        $at = strrpos($ref, '|');
        if ($at === false) {
            throw new LocalizedException(__('Invalid image reference %1.', $ref));
        }
        return [substr($ref, 0, $at), (int)substr($ref, $at + 1)];
    }
}
