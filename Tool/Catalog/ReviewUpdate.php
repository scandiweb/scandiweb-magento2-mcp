<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Catalog;

use Scandiweb\Mcp\Api\OptionalToolInterface;
use Scandiweb\Mcp\Model\Catalog\Reviews;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\Target\ReviewStatusTarget;
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractProposeTool;

class ReviewUpdate extends AbstractProposeTool implements OptionalToolInterface
{
    public function __construct(ChangeService $changes, TargetPool $targets, McpTokenUserContext $userContext, Config $config, private readonly Reviews $reviews)
    {
        parent::__construct($changes, $targets, $userContext, $config);
    }

    public function toolName(): string
    {
        return 'catalog_review_update';
    }

    public function toolTitle(): string
    {
        return 'Propose approving or hiding a review';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a new status for one product review (id from catalog_review_list): approved shows it in the shop, not_approved and pending hide it. The text cannot be changed. Nothing changes until a human approves; Revert puts the old status back.';
    }

    public function isOffered(): bool
    {
        return $this->reviews->available();
    }

    public function notOfferedReason(): string
    {
        return Reviews::MISSING;
    }

    protected function targetType(): string
    {
        return ReviewStatusTarget::TYPE;
    }

    protected function refSchema(): array
    {
        return ['review_id' => ['type' => 'integer', 'minimum' => 1]];
    }

    protected function ref(array $arguments): string
    {
        return (string)$arguments['review_id'];
    }
}
