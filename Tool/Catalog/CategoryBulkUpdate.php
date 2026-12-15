<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Catalog;

use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Change\BatchTargetInterface;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\Target\CategoryRowTarget;
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractProposeTool;

/**
 * catalog_category_update for many categories and store views in one proposal.
 */
class CategoryBulkUpdate implements RoleScopedToolInterface
{
    public const TYPE = 'category_bulk';
    public const MAX_ROWS = 200;

    public function __construct(
        private readonly ChangeService $changes,
        private readonly TargetPool $targets,
        private readonly McpTokenUserContext $userContext,
        private readonly Config $config
    ) {
    }

    public function toolName(): string
    {
        return 'catalog_category_bulk_update';
    }

    public function toolTitle(): string
    {
        return 'Propose a change to many categories';
    }

    public function aiGuidance(): string
    {
        return 'Proposes changes to up to ' . self::MAX_ROWS . ' category rows in one go, typically SEO texts (description, meta_title, '
            . 'meta_keywords, meta_description) for many categories and store views. Each row: category_id, optional store_id (omit for '
            . 'All Store Views), changes. The same category may appear once per store view. In a store view only the given fields get '
            . 'store values; an empty value switches the field back to "Use Default Value". After a url_key change the old URL 301-redirects if the store\'s permanent-redirect setting is on; a store view with its own url_key keeps its URL until it is changed there. '
            . 'Read the current texts first with catalog_category_get. Nothing changes until a human approves; one approval applies '
            . 'every row, one Revert restores every row exactly (including "Use Default Value"). Rows that already have the values are skipped.';
    }

    public function argumentsSchema(): array
    {
        $changes = ['type' => 'object', 'properties' => AbstractProposeTool::fieldProperties($this->target()->getFields()),
            'additionalProperties' => false, 'minProperties' => 1];
        return [
            'type' => 'object',
            'properties' => [
                'rows' => ['type' => 'array', 'minItems' => 1, 'maxItems' => self::MAX_ROWS, 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'category_id' => ['type' => 'integer', 'minimum' => 1],
                        'store_id' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Store view id; omit or 0 for All Store Views.'],
                        'changes' => $changes,
                    ],
                    'required' => ['category_id', 'changes'],
                    'additionalProperties' => false,
                ]],
                'reason' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why, in one sentence. Shown to the approving admin.'],
            ],
            'required' => ['rows'],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return $this->target()->requiredPermission();
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $rows = [];
        foreach ($arguments['rows'] as $row) {
            $storeId = (int)($row['store_id'] ?? 0);
            $changes = (array)$row['changes'];
            if (!$changes) {
                return ToolOutcome::fail(sprintf('No changes for category %d.', $row['category_id']));
            }
            if (!$storeId && array_key_exists('url_key', $changes) && trim((string)$changes['url_key']) === '') {
                return ToolOutcome::fail(sprintf('Category %d: the URL key for All Store Views cannot be empty.', $row['category_id']));
            }
            $rows[] = ['ref' => CategoryRowTarget::ref((int)$row['category_id'], $storeId), 'changes' => $changes];
        }
        $change = $this->changes->proposeBatch(
            (array)$this->userContext->getIdentity(),
            $this->toolName(),
            self::TYPE,
            null,
            $rows,
            $arguments['reason'] ?? null
        );
        $how = $this->config->isChatApprovalEnabled()
            ? 'Show the user the number of categories, the store views, the fields, a few rows and any warnings; the full before/after table is at review_url. If the user explicitly confirms, call change_apply with this change_id; or the user approves at review_url in Magento admin.'
            : 'Show the user the number of categories, the fields, a few rows, any warnings and the review_url. An admin must open it and click Approve in Magento admin; you cannot apply it yourself.';
        return ToolOutcome::ok([
            'applied' => false,
            'ref_format' => 'Row refs are "category_id" (All Store Views) or "category_id@store_id".',
            'undo' => 'One Revert on the review page restores every row.',
            'next_step' => $how,
        ] + $change);
    }

    private function target(): BatchTargetInterface
    {
        $target = $this->targets->get(self::TYPE);
        if (!$target instanceof BatchTargetInterface) {
            throw new LocalizedException(__('Bulk category changes are not available.'));
        }
        return $target;
    }
}
