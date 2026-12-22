<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Catalog\Api\ProductAttributeOptionManagementInterface;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Eav\Api\Data\AttributeOptionInterfaceFactory;
use Magento\Eav\Model\Entity\Attribute\Source\Table;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;

/**
 * Adds options to a dropdown or multiselect product attribute. Revert deletes them while no product uses them.
 */
class AttributeOptionTarget implements PreparingTargetInterface, RevertibleActionTargetInterface
{
    public const TYPE = 'attribute_option_add';
    public const ACL = 'Magento_Catalog::attributes_attributes';

    public function __construct(
        private readonly ProductAttributeRepositoryInterface $attributes,
        private readonly ProductAttributeOptionManagementInterface $options,
        private readonly AttributeOptionInterfaceFactory $optionFactory,
        private readonly ResourceConnection $resource
    ) {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return self::ACL;
    }

    public function getFields(): array
    {
        return ['action' => 'text', 'params' => 'text', 'what_happens' => 'text'];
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
        return [self::ACL];
    }

    public function isRevertible(array $payload): bool
    {
        return true;
    }

    public function getRevertAclResourcesFor(array $payload): array
    {
        return [self::ACL];
    }

    public function prepare(array $in): array
    {
        $attribute = $this->attribute((string)($in['attribute_code'] ?? ''));
        $labels = array_values(array_filter(array_map('trim', array_map('strval', (array)($in['labels'] ?? []))), 'strlen'));
        if (!$labels || count(array_unique(array_map('mb_strtolower', $labels))) !== count($labels)) {
            throw new LocalizedException(__('Give one or more different labels.'));
        }
        $this->assertNew($attribute, $labels);
        $code = $attribute->getAttributeCode();
        $warnings = str_contains((string)$attribute->getData('additional_data'), 'swatch')
            ? ['This attribute shows swatches; set the colour or image of the new options in the admin.'] : [];
        return [
            'ref' => $code,
            'label' => sprintf('Add %d option(s) to %s', count($labels), $code),
            'payload' => ['action' => 'add', 'params' => ['attribute_code' => $code, 'labels' => $labels],
                'what_happens' => [sprintf('Adds to %s (%s): %s. Admin label only; store view labels are set in the admin.', $attribute->getDefaultFrontendLabel(), $code, implode(', ', $labels))],
                'warnings' => $warnings, 'undo' => 'deletes the options again while no product uses them'],
            'warnings' => $warnings,
        ];
    }

    public function execute(array $payload): mixed
    {
        $p = (array)$payload['params'];
        $attribute = $this->attribute((string)$p['attribute_code']);
        $this->assertNew($attribute, (array)$p['labels']);
        $ids = [];
        foreach ((array)$p['labels'] as $label) {
            $ids[$label] = (int)str_replace('id_', '', (string)$this->options->add($p['attribute_code'], $this->optionFactory->create()->setLabel($label)));
        }
        return ['options' => $ids];
    }

    public function revertAction(array $payload, mixed $result = null): mixed
    {
        $code = (string)$payload['params']['attribute_code'];
        $attribute = $this->attribute($code);
        $ids = array_filter(array_map('intval', (array)($result['options'] ?? [])));
        $db = $this->resource->getConnection();
        foreach ($ids as $label => $id) {
            $used = $db->fetchOne($db->select()->from($attribute->getBackendTable(), ['COUNT(*)'])
                ->where('attribute_id = ?', (int)$attribute->getAttributeId())->where('FIND_IN_SET(?, value)', $id));
            if ($used) {
                throw new LocalizedException(__('Option "%1" is used by products now, so the options are kept.', $label));
            }
        }
        foreach ($ids as $id) {
            $this->options->delete($code, $id);
        }
        return ['note' => sprintf('%d option(s) deleted from %s.', count($ids), $code)];
    }

    private function assertNew(object $attribute, array $labels): void
    {
        $have = array_map(static fn(array $o) => mb_strtolower(trim((string)$o['label'])), $attribute->getSource()->getAllOptions(false, true));
        if ($same = array_filter($labels, static fn(string $l) => in_array(mb_strtolower($l), $have, true))) {
            throw new LocalizedException(__('%1 already has: %2.', $attribute->getAttributeCode(), implode(', ', $same)));
        }
    }

    private function attribute(string $code): object
    {
        try {
            $attribute = $this->attributes->get($code);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No product attribute "%1".', $code));
        }
        if (!in_array($attribute->getFrontendInput(), ['select', 'multiselect'], true) || !$attribute->getSource() instanceof Table) {
            throw new LocalizedException(__('%1 is not a dropdown with its own list of options.', $code));
        }
        return $attribute;
    }
}
