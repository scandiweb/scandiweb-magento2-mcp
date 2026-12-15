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
use Scandiweb\Mcp\Model\Change\ActionTargetInterface;

/**
 * A proposed REST call. At approval the route, the store rules and the approver's ACL are checked again,
 * then the call runs in-process as the approving admin.
 */
class ApiCallTarget implements ActionTargetInterface
{
    public function __construct(
        private readonly RouteCatalog $catalog,
        private readonly RoutePolicy $policy,
        private readonly RouteExecutor $executor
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
        return ['method' => 'text', 'path' => 'text', 'body' => 'text'];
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
        return $this->executor->execute($match['route'], $match['path_params'], is_array($body) ? $body : []);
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
