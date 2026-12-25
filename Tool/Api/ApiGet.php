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
use Scandiweb\Mcp\Model\Api\RouteExecutor;
use Scandiweb\Mcp\Model\Api\RoutePolicy;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Audit\SensitiveDataScrubber;
use Scandiweb\Mcp\Model\Privacy\UnknownFields;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

class ApiGet implements OptionalToolInterface, RoleScopedToolInterface
{
    private const MAX_OUTPUT = 60000;

    public function __construct(
        private readonly RouteCatalog $catalog,
        private readonly RoutePolicy $policy,
        private readonly RouteExecutor $executor,
        private readonly PiiMasker $piiMasker,
        private readonly SensitiveDataScrubber $scrubber,
        private readonly Config $config,
        private readonly AdminScope $adminScope,
        private readonly ApiScope $apiScope,
        private readonly CatalogScope $catalogScope
    ) {
    }

    public function toolName(): string
    {
        return 'api_get';
    }

    public function toolTitle(): string
    {
        return 'Read through any Magento REST GET route';
    }

    public function aiGuidance(): string
    {
        return 'Calls a Magento REST GET route by its concrete path (e.g. /V1/salesRules/12 or /V1/salesRules/search), with query parameters '
            . 'as an object (e.g. {"searchCriteria":{"pageSize":20,"filterGroups":[...]}}). Runs as you, with the route\'s own permission. '
            . 'Page size is capped at 100. Personal data is redacted unless your role may see it. Find routes with api_routes_search.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'path' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 500],
                'query' => ['type' => 'object', 'description' => 'Query / service parameters keyed by parameter name.'],
            ],
            'required' => ['path'],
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
        $match = $this->catalog->match('GET', $arguments['path']);
        if ($match === null) {
            return ToolOutcome::fail(sprintf('No GET route matches %s. Use api_routes_search.', $arguments['path']));
        }
        if ($reason = $this->policy->denialReason($match['route'])) {
            return ToolOutcome::fail($reason);
        }
        if (!$this->piiMasker->canSeePii() && ($field = self::personalFilter((array)($arguments['query'] ?? [])))) {
            return ToolOutcome::fail($this->piiMasker->isHidden() ? \Scandiweb\Mcp\Model\Privacy\CustomerDataGuard::REASON : sprintf('Filtering or sorting by "%s" needs the role permission to see personal data; the values would be masked anyway.', $field));
        }
        $scope = $this->adminScope->current();
        $query = (array)($arguments['query'] ?? []);
        $scopeNote = null;
        if ($scope->isRestricted()) {
            $query = $this->apiScope->prepareRead($scope, $match, $query);
            // Without this the values of the default store view would show, which may be another website.
            $output = $this->catalogScope->run(fn() => $this->executor->execute($match['route'], $match['path_params'], $query), $scope->storeIds()[0] ?? 0);
            [$output, $scopeNote] = $this->apiScope->filterRead($scope, $match['route'], $output);
        } else {
            $output = $this->executor->execute($match['route'], $match['path_params'], $query);
        }
        if (!$this->piiMasker->canSeePii()) {
            $output = UnknownFields::hide($this->scrubber->scrub($output), !str_starts_with($match['route']['class'], 'Magento\\'));
        }
        $json = (string)json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($json) > self::MAX_OUTPUT) {
            return ToolOutcome::fail(sprintf('The result is too large (%d bytes). Narrow it with searchCriteria filters or a smaller pageSize.', strlen($json)));
        }
        $path = (string)$arguments['path'];
        $note = preg_match('#^/V1/categories/\d+/products|^/V1/products/[^/]+/(links|children)#', $path)
            ? 'This list comes from the store index: it shows only enabled products and may miss changes until the indexers run (cron). '
                . 'After a write, check the product itself (catalog_product_get) for its category links or product links.'
            : null;
        return ToolOutcome::ok([
            'route' => 'GET ' . $match['route']['url'],
            'pii_redacted' => !$this->piiMasker->canSeePii(),
            'result' => $output,
        ] + (str_contains($json, UnknownFields::HIDDEN) ? ['hidden_fields' => 'Texts in fields the connector does not know are held back in records about people.'] : []) + ($note ? ['note' => $note] : [])
            + ($scopeNote ? ['websites' => $scopeNote] : []));
    }

    /**
     * A filter, sort or parameter on personal data: masked values could otherwise be rebuilt from counts (email "a%", "ab%"…).
     */
    public static function personalFilter(array $query): ?string
    {
        foreach ($query as $name => $value) {
            if ($name !== 'searchCriteria' && \Scandiweb\Mcp\Model\Audit\SensitiveDataScrubber::isPersonal((string)$name)) {
                return (string)$name;
            }
        }
        $criteria = (array)($query['searchCriteria'] ?? []);
        foreach ((array)($criteria['filterGroups'] ?? $criteria['filter_groups'] ?? []) as $group) {
            foreach ((array)($group['filters'] ?? []) as $filter) {
                $field = (string)($filter['field'] ?? '');
                if ($field !== '' && \Scandiweb\Mcp\Model\Audit\SensitiveDataScrubber::isPersonal($field)) {
                    return $field;
                }
            }
        }
        foreach ((array)($criteria['sortOrders'] ?? $criteria['sort_orders'] ?? []) as $sort) {
            $field = (string)($sort['field'] ?? '');
            if ($field !== '' && \Scandiweb\Mcp\Model\Audit\SensitiveDataScrubber::isPersonal($field)) {
                return $field;
            }
        }
        return null;
    }
}
