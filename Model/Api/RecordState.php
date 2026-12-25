<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);
namespace Scandiweb\Mcp\Model\Api;

use Magento\Framework\Api\SimpleDataObjectConverter;
use Magento\Framework\Exception\NoSuchEntityException;
use Scandiweb\Mcp\Model\Audit\SensitiveDataScrubber;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;

/**
 * Before/after and undo for REST writes, for any module: finds the GET route that returns the same data type the
 * write takes, and works only on the fields that were sent. Where no such route exists there is no undo.
 *
 * POST is left out on purpose: some POST routes update an existing record, so "undo by delete" could destroy it.
 */
class RecordState
{
    /** Creating these again would lose orders, links, values or history, so a DELETE of them has no undo. */
    private const NOT_RECREATED = [
        'Magento\\Catalog\\', 'Magento\\Eav\\', 'Magento\\Sales\\', 'Magento\\Quote\\', 'Magento\\Company\\',
        'Magento\\NegotiableQuote\\', 'Magento\\SharedCatalog\\', 'Magento\\Customer\\Api\\Data\\CustomerInterface',
        'Magento\\Customer\\Api\\Data\\AddressInterface', 'Magento\\Store\\', 'Magento\\Inventory',
    ];

    private const TIMESTAMP = '/^((created|updated?)_(at|time)|creation_time|modified_at)$/';

    public function __construct(
        private readonly RouteCatalog $catalog,
        private readonly RoutePolicy $policy,
        private readonly RouteExecutor $executor,
        private readonly CatalogScope $scope
    ) {
    }

    /**
     * The record as it is now, limited to the fields a PUT sends; for a DELETE the whole record.
     *
     * @return array|null null when it cannot be read back
     */
    public function current(array $route, string $path, array $body, int $storeId): ?array
    {
        if ($route['method'] === 'DELETE') {
            $get = $this->catalog->match('GET', $path);
            return $get && $this->isRecord($this->catalog->returnType($get['route'])) ? $this->read($get, $storeId) : null;
        }
        $full = $this->full($route, $path, $body, $storeId);
        return $full === null ? null : [key($full) => self::pick($body[key($full)], current($full))];
    }

    /**
     * The whole record a PUT writes, under its body key.
     */
    public function full(array $route, string $path, array $body, int $storeId): ?array
    {
        if ($route['method'] !== 'PUT' || !($param = $this->recordParam($route, $body))) {
            return null;
        }
        [$key, $type] = $param;
        $get = $this->readRoute($path, $type) ?? (is_scalar($body[$key]['id'] ?? null)
            ? $this->readRoute(rtrim($path, '/') . '/' . rawurlencode((string)$body[$key]['id']), $type) : null);
        $record = $get ? $this->read($get, $storeId) : null;
        return $record === null ? null : [$key => $record];
    }

    /** The record a DELETE names is not there any more (as opposed to: may not be read). */
    public function isGone(string $path): bool
    {
        $get = $this->catalog->match('GET', $path);
        if ($get === null || $this->policy->denialReason($get['route']) !== null) {
            return false;
        }
        try {
            $this->scope->run(fn() => $this->executor->execute($get['route'], $get['path_params'], []), 0);
        } catch (NoSuchEntityException) {
            return true;
        } catch (\Exception) {
            return false;
        }
        return false;
    }

    /** In a store view a catalog read returns inherited values; writing those back would turn them into overrides. */
    public function canUndoUpdate(int $storeId): bool
    {
        return $storeId === 0;
    }

    /**
     * How to create a deleted record again.
     *
     * @return array{route: array, body: array}|null
     */
    public function recreate(array $deleteRoute, string $path, array $record): ?array
    {
        $get = $this->catalog->match('GET', $path);
        $type = $get ? $this->catalog->returnType($get['route']) : '';
        foreach (self::NOT_RECREATED as $prefix) {
            if ($type === '' || str_starts_with($type, $prefix)) {
                return null;
            }
        }
        $last = (string)end($get['path_params']);
        foreach ($record as $key => $value) {
            if ($value === null || (preg_match('/(^|_)id$/', (string)$key) && is_scalar($value) && (string)$value === $last)) {
                unset($record[$key]);
            }
        }
        foreach ($this->catalog->all() as $route) {
            if ($route['method'] !== 'POST' || str_contains($route['url'], ':') || $route['class'] !== $deleteRoute['class']
                || $this->policy->denialReason($route) !== null) {
                continue;
            }
            foreach ($this->catalog->parameters($route) as $param) {
                if (ltrim($param['type'], '\\') === $type) {
                    return ['route' => $route, 'body' => [$param['name'] => $record]];
                }
            }
        }
        return null;
    }

    /** The original body with the old values in it, plus the old values of fields the save changed on its own. */
    public static function undoBody(array $body, array $before, array $sideEffects = []): array
    {
        foreach ($sideEffects as $key => $fields) {
            if (isset($fields['custom_attributes'], $before[$key]['custom_attributes'])) {
                $fields['custom_attributes'] = array_merge($before[$key]['custom_attributes'], $fields['custom_attributes']);
            }
            $before[$key] = array_replace($before[$key] ?? [], $fields);
        }
        return array_replace($body, $before);
    }

    /** For a save that resets what is left out: the record's other plain fields go along with their values of now. */
    public static function withOtherFields(array $undo, array $now): array
    {
        foreach ($now as $key => $record) {
            foreach ($record as $field => $value) {
                if ($value !== null && is_scalar($value) && !preg_match(self::TIMESTAMP, (string)$field)
                    && !array_key_exists($field, $undo[$key]) && !array_key_exists(SimpleDataObjectConverter::snakeCaseToCamelCase((string)$field), $undo[$key])) {
                    $undo[$key][$field] = $value;
                }
            }
        }
        return $undo;
    }

    /**
     * Old values of fields nobody sent that the save changed anyway: some Magento saves reset what is left out.
     */
    public static function sideEffects(array $body, array $before, array $after): array
    {
        $key = key($before);
        $sent = [];
        foreach (array_keys((array)($body[$key] ?? [])) as $name) {
            $sent[SimpleDataObjectConverter::camelCaseToSnakeCase((string)$name)] = $body[$key][$name];
        }
        $out = [];
        foreach ($before[$key] as $field => $old) {
            $new = $after[$key][$field] ?? null;
            if (self::same($old, $new) || preg_match(self::TIMESTAMP, (string)$field)) {
                continue;
            }
            if (!array_key_exists($field, $sent)) {
                $out[$field] = $old;
            } elseif ($field === 'custom_attributes') {
                $codes = array_column((array)$sent[$field], 'attribute_code');
                $now = array_column((array)$new, 'value', 'attribute_code');
                foreach ((array)$old as $attribute) {
                    $code = $attribute['attribute_code'] ?? '';
                    if (!in_array($code, $codes, true) && !self::same($attribute['value'] ?? null, $now[$code] ?? null)) {
                        $out[$field][] = $attribute;
                    }
                }
            }
        }
        return $out ? [$key => $out] : [];
    }

    /**
     * @return string[] names of the sent fields whose value differs
     */
    public static function changedFields(array $a, array $b): array
    {
        $names = [];
        foreach ($a as $key => $record) {
            foreach ((array)$record as $field => $value) {
                $other = $b[$key][$field] ?? null;
                if (self::same($value, $other)) {
                    continue;
                }
                if ($field !== 'custom_attributes' && $field !== 'customAttributes') {
                    $names[] = (string)$field;
                    continue;
                }
                $old = array_column((array)$other, 'value', 'attribute_code');
                foreach ((array)$value as $attribute) {
                    $code = (string)($attribute['attribute_code'] ?? '');
                    if (!self::same($attribute['value'] ?? null, $old[$code] ?? null)) {
                        $names[] = $code;
                    }
                }
            }
        }
        return $names;
    }

    /** @return string[] sent fields that hold personal data */
    public static function personalFields(array $sent): array
    {
        $names = [];
        foreach ($sent as $record) {
            $codes = array_column((array)($record['custom_attributes'] ?? $record['customAttributes'] ?? []), 'attribute_code');
            foreach (array_merge(array_keys((array)$record), $codes) as $name) {
                if (SensitiveDataScrubber::isPersonal((string)$name)) {
                    $names[] = (string)$name;
                }
            }
        }
        return $names;
    }

    public static function same(mixed $a, mixed $b): bool
    {
        if (is_array($a) && is_array($b)) {
            if (array_is_list($a) !== array_is_list($b) && $a && $b || count($a) !== count($b)) {
                return false;
            }
            foreach ($a as $key => $value) {
                if (!array_key_exists($key, $b) || !self::same($value, $b[$key])) {
                    return false;
                }
            }
            return true;
        }
        if (is_array($a) || is_array($b)) {
            return in_array($a, [null, []], true) && in_array($b, [null, []], true);
        }
        $a = is_bool($a) ? (int)$a : $a;
        $b = is_bool($b) ? (int)$b : $b;
        if ((string)$a === (string)$b) {
            return true;
        }
        // "10.0000" and 10 are the same price; "007" and "7" are different codes.
        $number = '/^-?(0|[1-9]\d{0,14})(\.\d+)?$/';
        return preg_match($number, (string)$a) && preg_match($number, (string)$b) && abs((float)$a - (float)$b) < 0.00001;
    }

    /** The value now of everything that was sent, in the same shape. */
    private static function pick(mixed $sent, mixed $now): mixed
    {
        if (!is_array($sent) || $sent === [] || array_is_list($sent) || ($now !== null && !is_array($now))) {
            return $now;
        }
        $out = [];
        foreach ($sent as $key => $value) {
            $name = SimpleDataObjectConverter::camelCaseToSnakeCase((string)$key);
            if ($name === 'custom_attributes' && is_array($value) && array_is_list($value)) {
                $old = array_column((array)($now[$name] ?? []), 'value', 'attribute_code');
                $out[$key] = array_map(static fn($a) => ['attribute_code' => $a['attribute_code'] ?? '', 'value' => $old[$a['attribute_code'] ?? ''] ?? ''], $value);
                continue;
            }
            $out[$key] = self::pick($value, $now[$name] ?? $now[$key] ?? null);
        }
        return $out;
    }

    /** @return array{0: string, 1: string}|null body key and data type of the one record a write takes */
    private function recordParam(array $route, array $body): ?array
    {
        $found = [];
        foreach ($this->catalog->parameters($route) as $param) {
            $type = ltrim($param['type'], '\\');
            if (!$this->isRecord($type)) {
                continue;
            }
            foreach ([$param['name'], SimpleDataObjectConverter::camelCaseToSnakeCase($param['name'])] as $key) {
                if (is_array($body[$key] ?? null) && $body[$key] && !array_is_list($body[$key])) {
                    $found[$key] = [$key, $type];
                }
            }
        }
        return count($found) === 1 ? reset($found) : null;
    }

    private function readRoute(string $path, string $type): ?array
    {
        $get = $this->catalog->match('GET', $path);
        return $get && $this->catalog->returnType($get['route']) === $type ? $get : null;
    }

    private function read(array $get, int $storeId): ?array
    {
        if ($this->policy->denialReason($get['route']) !== null) {
            return null;
        }
        try {
            $record = $this->scope->run(fn() => $this->executor->execute($get['route'], $get['path_params'], []), $storeId);
        } catch (\Exception) {
            return null;
        }
        return is_array($record) && $record && !array_is_list($record) ? $record : null;
    }

    private function isRecord(string $type): bool
    {
        return str_contains($type, '\\Data\\') && !str_ends_with($type, '[]') && !str_contains($type, 'SearchResult');
    }
}
