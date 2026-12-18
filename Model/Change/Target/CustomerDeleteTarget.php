<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\AddressInterfaceFactory;
use Magento\Customer\Api\Data\RegionInterfaceFactory;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;

/**
 * Deletes a customer account (one-way, like Delete Customer in the admin) or one customer address (Revert adds it
 * again from the stored values, under a new id). The kind is set in di.xml.
 */
class CustomerDeleteTarget implements PreparingTargetInterface, RevertibleActionTargetInterface
{
    public function __construct(
        private readonly CustomerRepositoryInterface $customers,
        private readonly AddressRepositoryInterface $addresses,
        private readonly AddressInterfaceFactory $addressFactory,
        private readonly RegionInterfaceFactory $regionFactory,
        private readonly OrderRepositoryInterface $orders,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly string $kind = 'customer'
    ) {
    }

    public function getType(): string
    {
        return $this->kind === 'address' ? 'customer_address_delete' : 'customer_delete';
    }

    public function requiredPermission(): string
    {
        return $this->kind === 'address' ? CustomerTarget::ACL : 'Magento_Customer::delete';
    }

    public function getFields(): array
    {
        return ['action' => 'text', 'params' => 'text', 'what_happens' => 'text'];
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
        return [$this->requiredPermission()];
    }

    public function isRevertible(array $payload): bool
    {
        return $this->kind === 'address';
    }

    public function getRevertAclResourcesFor(array $payload): array
    {
        return [CustomerTarget::ACL];
    }

    public function prepare(array $in): array
    {
        return $this->kind === 'address' ? $this->prepareAddress($in) : $this->prepareCustomer($in);
    }

    private function prepareCustomer(array $in): array
    {
        $customer = $this->customer((int)($in['customer_id'] ?? 0));
        $id = (int)$customer->getId();
        $orders = $this->orders->getList($this->searchCriteriaBuilder->addFilter('customer_id', $id)->create())->getTotalCount();
        $warnings = [];
        if ($orders) {
            $warnings[] = sprintf('The customer has %d orders. The orders stay (with the name and addresses on them) but are no longer linked to an account.', $orders);
        }
        $lines = [
            sprintf('Deletes customer account #%d (%s %s), with its addresses and wishlist.', $id, $customer->getFirstname(), $customer->getLastname()),
            'The customer can no longer sign in; they can register again with the same email.',
            'This cannot be undone.',
        ];
        return [
            'ref' => (string)$id,
            'label' => sprintf('Delete customer #%d', $id),
            'payload' => [
                'action' => 'delete',
                'params' => ['customer_id' => $id, 'updated_at' => (string)$customer->getUpdatedAt()],
                'what_happens' => $lines,
                'warnings' => $warnings,
            ],
            'warnings' => $warnings,
        ];
    }

    private function prepareAddress(array $in): array
    {
        $address = $this->address((int)($in['address_id'] ?? 0));
        $id = (int)$address->getId();
        $customer = $this->customer((int)$address->getCustomerId());
        $billing = $id === (int)$customer->getDefaultBilling();
        $shipping = $id === (int)$customer->getDefaultShipping();
        $values = CustomerAddressTarget::values($address);
        $warnings = [];
        if ($billing || $shipping) {
            $warnings[] = sprintf('It is the default %s address; the customer has no default %s address after the delete.',
                $billing && $shipping ? 'billing and shipping' : ($billing ? 'billing' : 'shipping'), $billing && $shipping ? 'billing or shipping' : ($billing ? 'billing' : 'shipping'));
        }
        return [
            'ref' => (string)$id,
            'label' => sprintf('Delete address #%d of customer #%d', $id, $customer->getId()),
            'payload' => [
                'action' => 'delete_address',
                'params' => ['address_id' => $id, 'customer_id' => (int)$customer->getId(), 'values' => $values,
                    'default_billing' => $billing, 'default_shipping' => $shipping],
                'what_happens' => [sprintf('Deletes address #%d (%s) of customer #%d.', $id,
                    implode(', ', array_filter([str_replace("\n", ' ', (string)$values['street']), $values['postcode'], $values['city'], $values['country_id']])), $customer->getId())],
                'warnings' => $warnings,
                'undo' => 'adds the address again (with a new id) and restores its default flags',
            ],
            'warnings' => $warnings,
        ];
    }

    public function execute(array $payload): mixed
    {
        $p = (array)$payload['params'];
        if ($this->kind === 'address') {
            $now = CustomerAddressTarget::values($this->address((int)$p['address_id']));
            if ($now != (array)$p['values']) {
                throw new LocalizedException(__('Address #%1 was changed after the delete was proposed; nothing was deleted.', $p['address_id']));
            }
            $this->addresses->deleteById((int)$p['address_id']);
            return ['deleted_address' => (int)$p['address_id']];
        }
        $customer = $this->customer((int)$p['customer_id']);
        if ((string)$customer->getUpdatedAt() !== (string)$p['updated_at']) {
            throw new LocalizedException(__('Customer #%1 was changed after the delete was proposed; nothing was deleted. Propose it again if it should still go.', $p['customer_id']));
        }
        $this->customers->deleteById((int)$p['customer_id']);
        return ['deleted_customer' => (int)$p['customer_id']];
    }

    public function revertAction(array $payload, mixed $result = null): mixed
    {
        if ($this->kind !== 'address') {
            throw new LocalizedException(__('Deleting a customer cannot be undone.'));
        }
        $p = (array)$payload['params'];
        $this->customer((int)$p['customer_id']);
        $values = (array)$p['values'];
        $address = $this->addressFactory->create();
        $address->setRegion($this->regionFactory->create()->setRegion($values['region'] ?? null)->setRegionId(isset($values['region_id']) ? (int)$values['region_id'] : null));
        CustomerAddressTarget::fill($address, array_diff_key($values, ['region' => 1]));
        $address->setCustomerId((int)$p['customer_id'])->setIsDefaultBilling((bool)$p['default_billing'])->setIsDefaultShipping((bool)$p['default_shipping']);
        $id = (int)$this->addresses->save($address)->getId();
        return ['note' => sprintf('Address added again as #%d.', $id), 'address_id' => $id];
    }

    private function customer(int $id): \Magento\Customer\Api\Data\CustomerInterface
    {
        try {
            return $this->customers->getById($id);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No customer with id %1.', $id));
        }
    }

    private function address(int $id): \Magento\Customer\Api\Data\AddressInterface
    {
        try {
            return $this->addresses->getById($id);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No customer address with id %1.', $id));
        }
    }
}
