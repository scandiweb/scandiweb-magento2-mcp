<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Change\ScopedAclTargetInterface;
use Scandiweb\Mcp\Model\StoreConfig\FieldResolver;

/**
 * One config value at one scope. ref = "<path>@<scope>:<scope_id>". The stored value at exactly that scope is
 * compared and written; null means "not set here, inherited" — reverting such a change removes the override again.
 * An empty string is a value of its own (kind "config"), not "inherited".
 */
class ConfigTarget implements ScopedAclTargetInterface
{
    public function __construct(
        private readonly FieldResolver $fields,
        private readonly ResourceConnection $resource,
        private readonly WriterInterface $writer,
        private readonly TypeListInterface $cacheTypes,
        private readonly ReinitableConfigInterface $reinitableConfig
    ) {
    }

    public static function ref(string $path, string $scope, int $scopeId): string
    {
        return $path . '@' . $scope . ':' . $scopeId;
    }

    public function getType(): string
    {
        return 'config';
    }

    public function requiredPermission(): string
    {
        return 'Magento_Config::config';
    }

    public function requiredPermissionsForRef(string $ref): array
    {
        $field = $this->field($this->parse($ref)['path']);
        return array_values(array_filter(['Magento_Config::config', $field['resource']]));
    }

    public function getFields(): array
    {
        return ['value' => 'config'];
    }

    public function load(string $ref, ?int $storeId): array
    {
        $r = $this->parse($ref);
        $field = $this->field($r['path']);
        $connection = $this->resource->getConnection();
        $value = $connection->fetchOne(
            $connection->select()->from($this->resource->getTableName('core_config_data'), ['value'])
                ->where('path = ?', $r['path'])->where('scope = ?', $r['scope'])->where('scope_id = ?', $r['scope_id'])
        );
        return [
            'label' => sprintf('%s (%s) — %s', $field['label'], $r['path'], $r['scope'] === 'default' ? 'default' : $r['scope'] . ' #' . $r['scope_id']),
            'values' => ['value' => $value === false ? null : (string)$value],
        ];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $r = $this->parse($ref);
        $field = $this->field($r['path']);
        if (!$field['writable']) {
            throw new LocalizedException(__('%1: %2', $r['path'], $field['why_not']));
        }
        if ($locked = $this->fields->lockedReason($r['path'], $r['scope'], $r['scope_id'])) {
            throw new LocalizedException(__('%1: %2', $r['path'], $locked));
        }
        $value = $values['value'] ?? null;
        if ($value === null) {
            $this->writer->delete($r['path'], $r['scope'], $r['scope_id']);
        } else {
            $this->writer->save($r['path'], (string)$value, $r['scope'], $r['scope_id']);
        }
        $this->cacheTypes->cleanType('config');
        $this->reinitableConfig->reinit();
    }

    private function parse(string $ref): array
    {
        if (!preg_match('#^([a-z0-9_]+/[a-z0-9_]+/[a-z0-9_]+)@(default|websites|stores):(\d+)$#i', $ref, $m)) {
            throw new LocalizedException(__('Bad config reference %1.', $ref));
        }
        return ['path' => $m[1], 'scope' => $m[2], 'scope_id' => (int)$m[3]];
    }

    private function field(string $path): array
    {
        return $this->fields->resolve($path) ?? throw new LocalizedException(__('Unknown setting %1.', $path));
    }
}
