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
use Scandiweb\Mcp\Model\Api\RouteCatalog;
use Scandiweb\Mcp\Model\Api\RouteExecutor;
use Scandiweb\Mcp\Model\Api\RoutePolicy;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Change\ActionTargetInterface;

/**
 * A proposed REST call. At approval the route, the store rules and the approver's ACL are checked again,
 * then the call runs in-process as the approving admin, in All Store Views: in the REST area the current store is
 * the default store view, where a repository save would copy every value into that store view.
 */
class ApiCallTarget implements ActionTargetInterface
{
    public function __construct(
        private readonly RouteCatalog $catalog,
        private readonly RoutePolicy $policy,
        private readonly RouteExecutor $executor,
        private readonly CatalogScope $scope
    ) {
    }

    public function getType(): string
    {
        return 'api_call';
    }

    public function requiredPermission(): string
    {
        return 'Scandiweb_Mcp::use';
    }

    public function getFields(): array
    {
        return ['method' => 'text', 'path' => 'text', 'store' => 'text', 'body' => 'text', 'what_happens' => 'text', 'warnings' => 'text', 'undo' => 'text'];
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
        return array_values(array_diff($this->route($payload)['route']['resources'], ['anonymous']));
    }

    public function execute(array $payload): mixed
    {
        $match = $this->route($payload);
        if ($reason = $this->policy->denialReason($match['route'])) {
            throw new LocalizedException(__($reason));
        }
        $body = json_decode((string)($payload['body'] ?? '{}'), true);
        if ($reason = RoutePolicy::bodyDenialReason(is_array($body) ? $body : [])) {
            throw new LocalizedException(__($reason));
        }
        $storeId = (int)($payload['store_id'] ?? 0);
        if ($storeId > 0 && !isset($this->scope->storeViews()[$storeId])) {
            throw new LocalizedException(__('Store view %1 of this proposal no longer exists.', $storeId));
        }
        $result = $this->scope->run(fn() => $this->executor->execute($match['route'], $match['path_params'], is_array($body) ? $body : []), $storeId);
        if ($result === false) {
            // e.g. an email route when the store cannot send mail: Magento reports false instead of throwing
            throw new LocalizedException(__('Magento answered false: %1 %2 did not do its job (for an email: it was not sent). Marked as failed.',
                $match['route']['method'], $payload['path'] ?? ''));
        }
        return $result;
    }

    /**
     * What the approver is told about a REST call: what runs, where, and that there is no automatic undo.
     *
     * @return array{what_happens: string[], warnings: string[], undo: string}
     */
    public static function describe(array $route, string $path, array $body, ?string $store = null): array
    {
        $method = strtoupper((string)$route['method']);
        $lines = [sprintf('Calls %s %s (%s::%s) as the approving admin, with the route\'s own Magento permission.',
            $method, $path, $route['class'], $route['service_method'])];
        $lines[] = $store === null
            ? 'Runs in All Store Views (the admin default scope), so a save does not copy values into a store view.'
            : sprintf('Runs in store view %s: a cart or order belongs to it, and a catalog save stores its values for that store view.', $store);
        if ($body) {
            $keys = [];
            foreach ($body as $key => $value) {
                $keys[] = is_array($value) && !array_is_list($value) ? $key . ' (' . implode(', ', array_slice(array_keys($value), 0, 12)) . ')' : (string)$key;
            }
            $lines[] = 'Sends: ' . implode('; ', $keys) . '.';
        }
        $warnings = [];
        if ($method === 'DELETE') {
            $warnings[] = 'Deletes what the path names. There is no automatic undo.';
        }
        if (in_array($method, ['PUT', 'POST'], true) && preg_match('#^/V1/(products|categories)/#', $path) && !str_contains($path, '/links') && !str_contains($path, '/media')) {
            $warnings[] = 'A product or category save through REST stores the values it is given in All Store Views; values not sent stay as they are.';
        }
        if (str_contains($path, '/emails') || str_contains($path, '/notify')) {
            $lines[] = 'Sends an email. If Magento reports that it could not send it, the change is marked failed, not applied.';
        }
        return [
            'what_happens' => $lines,
            'warnings' => $warnings,
            'undo' => 'No automatic undo: reverse it with another call (for example a DELETE of what was created, or a PUT with the old values).',
        ];
    }

    /** Magento declares some use_config_* flags as int (e.g. use_config_min_sale_qty), so true/false is refused there; 1/0 works for all. */
    public static function normaliseBody(array $body): array
    {
        foreach ($body as $key => $value) {
            if (is_array($value)) {
                $body[$key] = self::normaliseBody($value);
            } elseif (is_bool($value) && is_string($key) && str_starts_with($key, 'use_config_')) {
                $body[$key] = (int)$value;
            }
        }
        return $body;
    }

    /** Cart routes need a real store view: a cart made in the admin scope (store 0) cannot be ordered (MSI finds no stock). */
    public static function needsStoreView(string $path): bool
    {
        return (bool)preg_match('#^/V1/(carts|customers/[^/]+/carts)(/|$)#i', $path);
    }

    private function route(array $payload): array
    {
        $match = $this->catalog->match((string)($payload['method'] ?? ''), (string)($payload['path'] ?? ''));
        if ($match === null) {
            throw new LocalizedException(__('No REST route %1 %2.', $payload['method'] ?? '', $payload['path'] ?? ''));
        }
        return $match;
    }
}
