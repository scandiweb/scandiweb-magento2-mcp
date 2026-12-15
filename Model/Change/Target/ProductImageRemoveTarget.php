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
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;

/**
 * Removes a gallery image. Magento deletes the file from pub/media when no other product uses it, so a copy is
 * kept in var/scandiweb_mcp/removed_images first; Revert adds that copy back with the same label, position, hidden
 * flag and the roles it had (as a new gallery entry, so with a new id and file name).
 */
class ProductImageRemoveTarget implements PreparingTargetInterface, RevertibleActionTargetInterface
{
    public const TYPE = 'product_image_remove';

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
        return ['action' => 'text', 'params' => 'text', 'what_happens' => 'text', 'undo' => 'text'];
    }

    public function load(string $ref, ?int $storeId): array
    {
        return ['label' => $ref, 'values' => []];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $this->execute($values);
    }

    public function requiredPermissionsFor(array $payload): array
    {
        return [ProductCreateTarget::ACL];
    }

    public function isRevertible(array $payload): bool
    {
        return true;
    }

    public function getRevertAclResourcesFor(array $payload): array
    {
        return [ProductCreateTarget::ACL];
    }

    public function prepare(array $in): array
    {
        $product = $this->gallery->product(trim((string)($in['sku'] ?? '')));
        $entryId = (int)($in['entry_id'] ?? 0);
        $entry = $this->gallery->entry($product['sku'], $entryId);
        $roles = array_keys(array_filter($this->gallery->roles($product['id']), fn($file) => $file === $entry->getFile()));
        $params = ['sku' => $product['sku'], 'product_id' => $product['id'], 'entry_id' => $entryId, 'file' => $entry->getFile()];
        $warnings = [];
        if ($roles) {
            $warnings[] = sprintf('It is the %s image; after removal the product has no image in that role until another image gets it.', implode(', ', $roles));
        }
        return [
            'ref' => $product['sku'],
            'label' => sprintf('Remove image #%d from SKU %s', $entryId, $product['sku']),
            'payload' => [
                'action' => 'remove',
                'params' => $params,
                'what_happens' => [
                    sprintf('Removes image %s (#%d, label "%s") from the gallery of SKU %s "%s".', $entry->getFile(), $entryId, (string)$entry->getLabel(), $product['sku'], $product['name']),
                    'Magento deletes the file when no other product uses it; a copy is kept in var/scandiweb_mcp/removed_images so Revert can add it back.',
                    'To only take it off the product page, hide it instead (catalog_product_image_update hidden=true).',
                ],
                'warnings' => $warnings,
                'undo' => 'adds the kept copy back with the same label, position and roles',
            ],
            'warnings' => $warnings,
        ];
    }

    public function execute(array $payload): mixed
    {
        $p = (array)$payload['params'];
        $product = $this->gallery->product((string)$p['sku']);
        $entry = $this->gallery->entry($product['sku'], (int)$p['entry_id']);
        if ($entry->getFile() !== $p['file']) {
            throw new LocalizedException(__('Image #%1 of SKU %2 is a different file now; nothing was removed.', $p['entry_id'], $p['sku']));
        }
        $backup = $this->gallery->backup((string)$entry->getFile());
        $roles = array_keys(array_filter($this->gallery->roles($product['id']), fn($file) => $file === $entry->getFile()));
        $this->gallery->remove($product['sku'], (int)$p['entry_id']);
        return [
            'backup' => $backup,
            'label' => $entry->getLabel(),
            'position' => (int)$entry->getPosition(),
            'hidden' => (bool)$entry->isDisabled(),
            'roles' => $roles,
        ];
    }

    public function revertAction(array $payload, mixed $result = null): mixed
    {
        $p = (array)$payload['params'];
        $product = $this->gallery->product((string)$p['sku']);
        $bytes = $this->gallery->readBackup((string)($result['backup'] ?? ''));
        $info = @getimagesizefromstring($bytes);
        if ($info === false) {
            throw new LocalizedException(__('The kept copy is not a readable image.'));
        }
        $now = $this->gallery->roles($product['id']);
        $types = array_values(array_filter((array)($result['roles'] ?? []), fn($role) => ($now[$role] ?? null) === null));
        $skipped = array_diff((array)($result['roles'] ?? []), $types);
        $extension = strtolower(pathinfo((string)$p['file'], PATHINFO_EXTENSION)) ?: 'jpg';
        $entryId = $this->gallery->add($product['sku'], $bytes, image_type_to_mime_type($info[2]), Gallery::fileName($product['sku'], $extension),
            $result['label'] ?? null, (int)($result['position'] ?? 0), (bool)($result['hidden'] ?? false), $types);
        return ['note' => sprintf('Image added back to SKU %s as #%d.', $product['sku'], $entryId)
            . ($types ? ' Roles: ' . implode(', ', $types) . '.' : '')
            . ($skipped ? ' Not given back (another image has it now): ' . implode(', ', $skipped) . '.' : '')];
    }
}
