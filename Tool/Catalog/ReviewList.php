<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Catalog;

use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\OptionalToolInterface;
use Scandiweb\Mcp\Model\Catalog\Reviews;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

class ReviewList implements OptionalToolInterface
{
    public function __construct(private readonly Reviews $reviews, private readonly ProductResource $productResource, private readonly PiiMasker $pii)
    {
    }

    public function toolName(): string
    {
        return 'catalog_review_list';
    }

    public function toolTitle(): string
    {
        return 'Product reviews';
    }

    public function aiGuidance(): string
    {
        return 'Product reviews, newest first: status, product, title and text. Filter by status (pending = waiting for approval) or SKU. The reviewer name is hidden or masked, and emails and long numbers are removed from the text; a name written inside the text cannot be recognised. Change a status with catalog_review_update.';
    }

    public function requiredPermission(): string
    {
        return Reviews::ACL;
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function isOffered(): bool
    {
        return $this->reviews->available();
    }

    public function notOfferedReason(): string
    {
        return Reviews::MISSING;
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'status' => ['type' => 'string', 'enum' => array_keys(Reviews::STATUSES)],
                'sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
            ],
            'additionalProperties' => false,
        ];
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $productId = null;
        if (isset($arguments['sku']) && !($productId = (int)$this->productResource->getIdBySku($arguments['sku']))) {
            return ToolOutcome::fail(sprintf('No product with SKU "%s".', $arguments['sku']));
        }
        $found = $this->reviews->find($arguments['status'] ?? null, $productId, (int)($arguments['limit'] ?? 20));
        $skus = array_column($this->productResource->getProductsSku(array_map(static fn($r) => (int)$r->getEntityPkValue(), array_values($found['reviews']))), 'sku', 'entity_id');
        $rows = [];
        foreach ($found['reviews'] as $r) {
            $rows[] = ['id' => (int)$r->getReviewId(), 'status' => Reviews::statusName((int)$r->getStatusId()), 'created_at' => $r->getCreatedAt(),
                'sku' => $skus[(int)$r->getEntityPkValue()] ?? null, 'reviewer' => $this->pii->name($r->getNickname()),
                'title' => $this->pii->text((string)$r->getTitle()), 'text' => mb_substr($this->pii->text((string)$r->getDetail()), 0, 2000)];
        }
        return ToolOutcome::ok(['total' => $found['total'], 'reviews' => $rows]);
    }
}
