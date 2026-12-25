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
use Scandiweb\Mcp\Model\Api\RecordState;
use Scandiweb\Mcp\Model\Api\RouteCatalog;
use Scandiweb\Mcp\Model\Change\Target\ApiCallTarget;
use Scandiweb\Mcp\Model\Api\RouteExecutor;
use Scandiweb\Mcp\Model\Api\RoutePolicy;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Magento\Store\Model\StoreManagerInterface;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

/**
 * Proposes a write REST call. Nothing runs until an admin approves it.
 */
class ApiPropose implements OptionalToolInterface, RoleScopedToolInterface
{
    public function __construct(
        private readonly RouteCatalog $catalog,
        private readonly RoutePolicy $policy,
        private readonly RouteExecutor $executor,
        private readonly ChangeService $changes,
        private readonly McpTokenUserContext $userContext,
        private readonly Config $config,
        private readonly CatalogScope $scope,
        private readonly StoreManagerInterface $storeManager,
        private readonly RecordState $records,
        private readonly PiiMasker $piiMasker,
        private readonly AdminScope $adminScope,
        private readonly ApiScope $apiScope
    ) {
    }

    public function toolName(): string
    {
        return 'api_propose';
    }

    public function toolTitle(): string
    {
        return 'Propose a change through any Magento REST route';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a POST/PUT/DELETE call to a Magento REST route (e.g. POST /V1/salesRules to create a cart price rule, '
            . 'POST /V1/coupons/generate). The body is the JSON the REST API expects, keyed by service parameter names (see api_routes_search). '
            . 'Nothing runs until an admin approves it. When the record can be read back, a PUT shows the values before and after and can be reverted, '
            . 'and a DELETE keeps a copy that Revert creates again for simple records; "undo" in the answer says what applies. A POST has no automatic undo. Prefer the dedicated tools (catalog_product_update, cms_*_update) when they fit.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'method' => ['type' => 'string', 'enum' => ['POST', 'PUT', 'DELETE']],
                'path' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 500],
                'body' => ['type' => 'object', 'description' => 'Request body keyed by service parameter names, e.g. {"rule":{...}}.'],
                'store' => ['type' => 'string', 'maxLength' => 64, 'description' => 'Store view code to run the call in (e.g. "default"). Cart and order routes (/V1/carts..., /V1/customers/{id}/carts) run in the default store view when it is not given; every other route runs in All Store Views unless a store is given.'],
                'summary' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Plain-language summary for the approving admin, e.g. "Create cart rule: 10% off with code WINTER10".'],
                'reason' => ['type' => 'string', 'maxLength' => 2000],
            ],
            'required' => ['method', 'path', 'summary'],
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
        return true;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $match = $this->catalog->match($arguments['method'], $arguments['path']);
        if ($match === null) {
            return ToolOutcome::fail(sprintf('No %s route matches %s. Use api_routes_search.', $arguments['method'], $arguments['path']));
        }
        if ($reason = $this->policy->denialReason($match['route'])) {
            return ToolOutcome::fail($reason);
        }
        $route = $match['route'];
        if (isset($arguments['body']) && is_array($arguments['body'])) {
            $arguments['body'] = $this->executor->body($route, $match['path_params'], ApiCallTarget::normaliseBody($arguments['body']));
        }
        if ($reason = RoutePolicy::bodyDenialReason((array)($arguments['body'] ?? []))) {
            return ToolOutcome::fail($reason);
        }
        try {
            $this->executor->validate($route, $match['path_params'], (array)($arguments['body'] ?? []));
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            return ToolOutcome::fail('The request body is not valid for ' . $route['method'] . ' ' . $route['url'] . ': ' . $e->getMessage() . ' Nothing was proposed.');
        }
        $scope = $this->adminScope->current();
        if ($reason = $this->apiScope->denialReason($scope, $route)) {
            return ToolOutcome::fail($reason);
        }
        $storeId = 0;
        $storeCode = null;
        if (isset($arguments['store']) && $arguments['store'] !== '') {
            $storeViews = array_filter($this->scope->storeViews(), static fn(int $id): bool => $scope->hasStore($id), ARRAY_FILTER_USE_KEY);
            $storeId = (int)(array_search((string)$arguments['store'], $storeViews, true) ?: 0);
            if ($storeId === 0) {
                return ToolOutcome::fail(sprintf('No store view with code "%s". Known: %s.', $arguments['store'], implode(', ', $storeViews)));
            }
        } elseif (ApiCallTarget::needsStoreView((string)$arguments['path'])) {
            $storeId = (int)$this->storeManager->getDefaultStoreView()?->getId();
            if (!$scope->hasStore($storeId)) {
                $storeId = $scope->storeIds()[0] ?? 0;
            }
        }
        if ($storeId > 0) {
            $storeCode = $this->scope->storeViews()[$storeId] ?? null;
        }
        $belongs = $this->apiScope->assertWrite($scope, $match, (string)$arguments['path'], (array)($arguments['body'] ?? []), $storeId);
        $about = ApiCallTarget::describe($route, (string)$arguments['path'], (array)($arguments['body'] ?? []), $storeCode);
        $body = (array)($arguments['body'] ?? []);
        $before = $this->records->current($route, (string)$arguments['path'], $body, $storeId);
        $canRevert = false;
        if ($before !== null && $route['method'] === 'PUT') {
            $changed = RecordState::changedFields($before, $body);
            if (!$this->piiMasker->canSeePii()) {
                // Otherwise "nothing would change" confirms a guessed email or name.
                $changed = array_values(array_unique(array_merge($changed, RecordState::personalFields($before))));
            }
            if (!$changed) {
                return ToolOutcome::fail('Nothing would change: the record already has these values.');
            }
            $about['what_happens'][] = 'Changes: ' . implode(', ', $changed) . '.';
            if ($canRevert = $this->records->canUndoUpdate($storeId)) {
                $about['undo'] = 'Revert puts the old values of these fields back, if nobody changed them in the meantime.';
            }
        } elseif ($before !== null && $this->records->recreate($route, (string)$arguments['path'], $before)) {
            $canRevert = true;
            $about['undo'] = 'Revert creates the record again from the kept copy, with a new id. Links to it from other records are not restored.';
        }
        if ($before === null && $route['method'] !== 'POST') {
            $about['warnings'][] = 'The current values could not be read, so there is no before/after to compare. Check that the path names the right record.';
        }
        $change = $this->changes->proposeAction(
            (array)$this->userContext->getIdentity(),
            $this->toolName(),
            'api_call',
            $route['method'] . ' ' . $arguments['path'],
            $arguments['summary'] . ' — ' . $route['method'] . ' ' . $route['url'],
            [
                'method' => $route['method'],
                'path' => $arguments['path'],
                'store' => $storeCode ?? 'All Store Views',
                'store_id' => $storeId,
                'body' => (string)json_encode($arguments['body'] ?? new \stdClass(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ] + $about + ['can_revert' => $canRevert] + ($belongs ? ['belongs_to' => (string)json_encode($belongs)] : []),
            $arguments['reason'] ?? null,
            $before === null ? [] : ['body' => (string)json_encode($before, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
        );
        $how = $this->config->isChatApprovalEnabled()
            ? 'Show the user the summary and body. If the user explicitly confirms, call change_apply with this change_id; or approve via review_url in Magento admin.'
            : 'Show the user the summary and the review_url. An admin must approve it in Magento admin.';
        return ToolOutcome::ok(['applied' => false, 'what_happens' => $about['what_happens'], 'undo' => $about['undo'], 'next_step' => $how]
            + ($about['warnings'] ? ['warnings' => $about['warnings']] : []) + $change);
    }
}
