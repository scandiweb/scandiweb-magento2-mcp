<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Feedback;

use Magento\Framework\App\ResourceConnection;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Audit\SensitiveDataScrubber;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;

/**
 * "Not supported yet" backlog: what users wanted and no tool could do. Feeds the product roadmap.
 */
class RequestCapability implements RoleScopedToolInterface
{
    public const CATEGORIES = ['products', 'categories', 'orders', 'customers', 'marketing', 'content', 'inventory', 'reports', 'config', 'integration', 'other'];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly SensitiveDataScrubber $scrubber,
        private readonly McpTokenUserContext $userContext
    ) {
    }

    public function toolName(): string
    {
        return 'request_capability';
    }

    public function toolTitle(): string
    {
        return 'Report something not supported yet';
    }

    public function aiGuidance(): string
    {
        return 'Call this when the user asks for something that none of the available tools can do (or that is blocked), '
            . 'so the store team and scandiweb can add it. Describe the capability in one sentence, without customer names, emails or other personal data. '
            . 'Then tell the user it is not supported yet and was recorded.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'capability' => ['type' => 'string', 'minLength' => 5, 'maxLength' => 500, 'description' => 'What is missing, e.g. "Bulk-change prices of a category by a percentage".'],
                'category' => ['type' => 'string', 'enum' => self::CATEGORIES],
                'example_request' => ['type' => 'string', 'maxLength' => 1000, 'description' => 'The user request, paraphrased, without personal data.'],
            ],
            'required' => ['capability', 'category'],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Scandiweb_Mcp::use';
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $identity = (array)$this->userContext->getIdentity();
        $this->resource->getConnection()->insert($this->resource->getTableName('scandiweb_mcp_capability_request'), [
            'client_id' => $identity['client_id'] ?? null,
            'admin_user_id' => $identity['admin_user_id'] ?? null,
            'category' => $arguments['category'],
            'request' => (string)$this->scrubber->scrub($arguments['capability']),
            'example' => isset($arguments['example_request']) ? (string)$this->scrubber->scrub($arguments['example_request']) : null,
        ]);
        return ToolOutcome::ok([
            'recorded' => true,
            'message' => 'Recorded as a missing capability. Tell the user this is not supported yet and the request was passed on.',
        ]);
    }
}
