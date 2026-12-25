<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Api;

use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\OptionalToolInterface;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Acl\ApiScope;
use Scandiweb\Mcp\Model\Api\RouteCatalog;
use Scandiweb\Mcp\Model\Api\RoutePolicy;
use Scandiweb\Mcp\Model\Config;

class RoutesSearch implements OptionalToolInterface, RoleScopedToolInterface
{
    public function __construct(
        private readonly RouteCatalog $catalog,
        private readonly RoutePolicy $policy,
        private readonly Config $config,
        private readonly AdminScope $adminScope,
        private readonly ApiScope $apiScope
    ) {
    }

    public function toolName(): string
    {
        return 'api_routes_search';
    }

    public function toolTitle(): string
    {
        return 'Find Magento REST routes';
    }

    public function aiGuidance(): string
    {
        return 'Searches every REST route of this store (core and installed modules) by keyword in the URL or service name. '
            . 'Shows which ones you can use and why not. Use it when no dedicated tool exists; then call api_get (reads) or api_propose (changes, need approval). '
            . 'With few results it also lists the service method parameters (the JSON body / query keys).';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'maxLength' => 100, 'description' => 'e.g. "salesRule", "coupon", "amasty", "categories"'],
                'method' => ['type' => 'string', 'enum' => ['GET', 'POST', 'PUT', 'DELETE']],
                'only_usable' => ['type' => 'boolean', 'description' => 'Default true: hide routes you cannot use.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
            ],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Scandiweb_Mcp::use';
    }

    public function isOffered(): bool
    {
        return $this->config->isApiBridgeEnabled();
    }

    public function notOfferedReason(): string
    {
        return 'The REST bridge is switched off on this store.';
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $query = mb_strtolower(trim((string)($arguments['query'] ?? '')));
        $onlyUsable = $arguments['only_usable'] ?? true;
        $limit = (int)($arguments['limit'] ?? 20);
        $scope = $this->adminScope->current();
        $found = [];
        foreach ($this->catalog->all() as $route) {
            if (isset($arguments['method']) && $route['method'] !== $arguments['method']) {
                continue;
            }
            if ($query !== '' && !str_contains(mb_strtolower($route['url'] . ' ' . $route['class'] . ' ' . $route['service_method']), $query)) {
                continue;
            }
            $reason = $this->policy->denialReason($route) ?? $this->apiScope->denialReason($scope, $route);
            if ($onlyUsable && $reason !== null) {
                continue;
            }
            $found[] = ['route' => $route, 'reason' => $reason];
        }
        $total = count($found);
        $found = array_slice($found, 0, $limit);
        $items = [];
        foreach ($found as $f) {
            $r = $f['route'];
            $item = [
                'method' => $r['method'],
                'url' => $r['url'],
                'service' => $r['class'] . '::' . $r['service_method'],
                'acl' => $r['resources'],
                'usable' => $f['reason'] === null,
            ];
            if ($f['reason'] !== null) {
                $item['why_not'] = $f['reason'];
            }
            if (count($found) <= 15) {
                $item['parameters'] = $this->catalog->parameters($r);
            }
            $items[] = $item;
        }
        return ToolOutcome::ok(['total' => $total, 'shown' => count($items), 'routes' => $items]
            + ($scope->isRestricted() ? ['websites' => 'Your admin role is limited to some websites: only calls on their data work, and the call itself checks that.'] : []));
    }
}
