<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Customer;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrderBuilder;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Tool\AbstractReadTool;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

class CustomerSearch extends AbstractReadTool implements RoleScopedToolInterface
{
    public function __construct(
        SearchCriteriaBuilder $searchCriteriaBuilder,
        SortOrderBuilder $sortOrderBuilder,
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly PiiMasker $pii,
        private readonly AdminScope $adminScope
    ) {
        parent::__construct($searchCriteriaBuilder, $sortOrderBuilder);
    }

    public function toolName(): string
    {
        return 'customer_search';
    }

    public function toolTitle(): string
    {
        return 'Search customers';
    }

    public function aiGuidance(): string
    {
        return 'Find customer accounts by exact email, customer group, website or registration date. Newest first. Names and emails are masked unless the admin role may see personal data; '
            . 'without that permission the email filter is refused.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'email' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Exact email address. Needs the personal data permission.'],
                'group_id' => ['type' => 'integer', 'minimum' => 0],
                'website_id' => ['type' => 'integer', 'minimum' => 0],
                'created_from' => ['type' => 'string', 'maxLength' => 19, 'format' => 'datetime', 'description' => 'YYYY-MM-DD'],
            ] + self::pagingSchema(),
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Magento_Customer::manage';
    }

    public function invoke(array $arguments): ToolOutcome
    {
        if (($arguments['email'] ?? '') !== '' && !$this->pii->canSeePii()) {
            return ToolOutcome::fail('Your admin role may not see personal data (' . PiiMasker::RESOURCE . '), so it cannot search customers by email address.');
        }
        $filters = [];
        foreach (['email', 'group_id', 'website_id'] as $field) {
            if (isset($arguments[$field]) && $arguments[$field] !== '') {
                $filters[] = [$field, $arguments[$field], 'eq'];
            }
        }
        if (!empty($arguments['created_from'])) {
            $filters[] = ['created_at', $arguments['created_from'], 'gteq'];
        }
        $scope = $this->adminScope->current();
        if ($scope->isRestricted()) {
            $filters[] = ['website_id', $scope->websiteFilter(), 'in'];
        }
        $result = $this->customerRepository->getList($this->criteria($filters, $arguments, 'created_at'));
        $items = [];
        foreach ($result->getItems() as $customer) {
            $items[] = [
                'id' => (int)$customer->getId(),
                'email' => $this->pii->email($customer->getEmail()),
                'name' => $this->pii->name(trim($customer->getFirstname() . ' ' . $customer->getLastname())),
                'group_id' => (int)$customer->getGroupId(),
                'website_id' => (int)$customer->getWebsiteId(),
                'created_at' => $customer->getCreatedAt(),
            ];
        }
        return ToolOutcome::ok($this->paged($items, (int)$result->getTotalCount(), $arguments));
    }
}
