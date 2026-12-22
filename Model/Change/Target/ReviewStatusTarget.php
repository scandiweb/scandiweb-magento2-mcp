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
use Scandiweb\Mcp\Model\Catalog\ProductPageCache;
use Scandiweb\Mcp\Model\Catalog\Reviews;
use Scandiweb\Mcp\Model\Change\ValidatingTargetInterface;

/**
 * The status of one product review, saved like the admin: the product rating is counted again.
 */
class ReviewStatusTarget implements ValidatingTargetInterface
{
    public const TYPE = 'review_status';
    public const ACL = Reviews::ACL;

    public function __construct(private readonly Reviews $reviews, private readonly ProductPageCache $pageCache)
    {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return self::ACL;
    }

    public function getFields(): array
    {
        return ['status' => 'option'];
    }

    public function load(string $ref, ?int $storeId): array
    {
        $review = $this->reviews->get((int)$ref);
        return ['label' => sprintf('Review #%d of product #%d', $review->getId(), $review->getEntityPkValue()), 'values' => ['status' => Reviews::statusName((int)$review->getStatusId())]];
    }

    public function validateValue(string $field, mixed $value): mixed
    {
        return isset(Reviews::STATUSES[(string)$value]) ? $value : throw new LocalizedException(__('status must be one of %1.', implode(', ', array_keys(Reviews::STATUSES))));
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $review = $this->reviews->get((int)$ref);
        $review->setStatusId(Reviews::STATUSES[$values['status']])->save();
        $review->aggregate();
        $this->pageCache->clean([(int)$review->getEntityPkValue()]);
    }
}
