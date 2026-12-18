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
use Magento\Framework\Exception\NoSuchEntityException;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

class CustomerGet implements RoleScopedToolInterface
{
    public function __construct(
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly PiiMasker $pii,
        private readonly AdminScope $adminScope
    ) {
    }

    public function toolName(): string
    {
        return 'customer_get';
    }

    public function toolTitle(): string
    {
        return 'Get customer details';
    }

    public function aiGuidance(): string
    {
        return 'One customer account by id: group, website, dates and addresses (each with its id for customer_address_update, and default billing/shipping flags). Personal data is masked unless the admin role may see it.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['customer_id' => ['type' => 'integer', 'minimum' => 1]],
            'required' => ['customer_id'],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Magento_Customer::manage';
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        try {
            $customer = $this->customerRepository->getById($arguments['customer_id']);
        } catch (NoSuchEntityException) {
            return ToolOutcome::fail(sprintf('No customer with id %d.', $arguments['customer_id']));
        }
        if (!$this->adminScope->current()->hasWebsite((int)$customer->getWebsiteId())) {
            return ToolOutcome::fail(sprintf('No customer with id %d in the websites your admin role may access.', $arguments['customer_id']));
        }
        $addresses = [];
        foreach ((array)$customer->getAddresses() as $address) {
            $addressId = (int)$address->getId();
            $addresses[] = ['id' => $addressId] + $this->pii->address([
                'name' => trim($address->getFirstname() . ' ' . $address->getLastname()),
                'company' => $address->getCompany(),
                'street' => $address->getStreet(),
                'city' => $address->getCity(),
                'region' => $address->getRegion()?->getRegion(),
                'postcode' => $address->getPostcode(),
                'country_id' => $address->getCountryId(),
                'telephone' => $address->getTelephone(),
            ]) + [
                // The customer's own default ids are reliable; the address flags are not always filled on a repository read.
                'default_billing' => $addressId === (int)$customer->getDefaultBilling() || (bool)$address->isDefaultBilling(),
                'default_shipping' => $addressId === (int)$customer->getDefaultShipping() || (bool)$address->isDefaultShipping(),
            ];
        }
        return ToolOutcome::ok([
            'id' => (int)$customer->getId(),
            'email' => $this->pii->email($customer->getEmail()),
            'name' => $this->pii->name(trim($customer->getFirstname() . ' ' . $customer->getLastname())),
            'group_id' => (int)$customer->getGroupId(),
            'website_id' => (int)$customer->getWebsiteId(),
            'store_id' => (int)$customer->getStoreId(),
            'created_at' => $customer->getCreatedAt(),
            'updated_at' => $customer->getUpdatedAt(),
            'addresses' => $addresses,
        ]);
    }
}
