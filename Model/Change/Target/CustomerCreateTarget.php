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
use Magento\Customer\Api\Data\AddressInterface;
use Magento\Customer\Api\Data\AddressInterfaceFactory;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Customer\Api\Data\RegionInterfaceFactory;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use Scandiweb\Mcp\Model\Catalog\CatalogScope;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;

/**
 * Creates a customer account (like "Add New Customer" in the admin: no password, no welcome email) with an optional
 * address, or adds an address to an existing customer ("address" kind, set in di.xml). Revert deletes what was created
 * while nobody changed it and, for an account, while it has no orders.
 */
class CustomerCreateTarget implements PreparingTargetInterface, RevertibleActionTargetInterface
{
    private const ADDRESS_REQUIRED = ['street', 'city', 'country_id', 'telephone'];

    public function __construct(
        private readonly CustomerRepositoryInterface $customers,
        private readonly CustomerInterfaceFactory $customerFactory,
        private readonly AddressRepositoryInterface $addresses,
        private readonly AddressInterfaceFactory $addressFactory,
        private readonly RegionInterfaceFactory $regionFactory,
        private readonly CustomerTarget $customerTarget,
        private readonly CatalogScope $scope,
        private readonly StoreManagerInterface $storeManager,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly OrderRepositoryInterface $orders,
        private readonly string $kind = 'customer'
    ) {
    }

    public function getType(): string
    {
        return $this->kind === 'address' ? 'customer_address_add' : 'customer_create';
    }

    public function requiredPermission(): string
    {
        return CustomerTarget::ACL;
    }

    public function getFields(): array
    {
        return ['action' => 'text', 'params' => 'text', 'what_happens' => 'text', 'undo' => 'text'];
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
        return [CustomerTarget::ACL];
    }

    public function isRevertible(array $payload): bool
    {
        return true;
    }

    public function getRevertAclResourcesFor(array $payload): array
    {
        return [$this->kind === 'address' ? CustomerTarget::ACL : 'Magento_Customer::delete'];
    }

    public function prepare(array $in): array
    {
        return $this->kind === 'address' ? $this->prepareAddress($in) : $this->prepareCustomer($in);
    }

    private function prepareCustomer(array $in): array
    {
        $email = filter_var(trim((string)($in['email'] ?? '')), FILTER_VALIDATE_EMAIL) ?: throw new LocalizedException(__('A valid email is required.'));
        $first = trim((string)($in['firstname'] ?? ''));
        $last = trim((string)($in['lastname'] ?? ''));
        if ($first === '' || $last === '') {
            throw new LocalizedException(__('firstname and lastname are required.'));
        }
        $websites = isset($in['website']) ? $this->scope->resolveWebsites([$in['website']]) : array_keys($this->scope->websites());
        if (count($websites) !== 1) {
            throw new LocalizedException(__('This store has several websites; say which one the account belongs to (website = code or id).'));
        }
        $websiteId = (int)$websites[0];
        $criteria = $this->searchCriteriaBuilder->addFilter('email', $email)->addFilter('website_id', $websiteId)->create();
        if ($this->customers->getList($criteria)->getTotalCount() > 0) {
            throw new LocalizedException(__('A customer of this website already uses that email.'));
        }
        $params = [
            'firstname' => $first, 'lastname' => $last, 'email' => $email, 'website_id' => $websiteId,
            'group_id' => isset($in['group']) ? (int)$this->customerTarget->group((string)$in['group']) : null,
            'dob' => isset($in['dob']) && $in['dob'] !== '' ? (string)$in['dob'] : null,
            'address' => isset($in['address']) ? $this->cleanAddress((array)$in['address'], $first, $last) : null,
        ];
        $lines = [
            sprintf('Creates a customer account for %s %s <%s> in website #%d%s.', $first, $last, $email, $websiteId,
                $params['group_id'] !== null ? ', group #' . $params['group_id'] : ' (default group)'),
            'No password and no welcome email, like "Add New Customer" in the admin: the customer sets a password with "Forgot password".',
            $params['address'] ? 'Address (default billing and shipping): ' . $this->describe($params['address']) . '.' : 'No address.',
            'Revert deletes the account again while it is unchanged and has no orders.',
        ];
        return $this->prepared('create', $params, $lines, sprintf('Create customer %s', $email), $email, 'deletes the account again if unchanged and without orders');
    }

    private function prepareAddress(array $in): array
    {
        $customerId = (int)($in['customer_id'] ?? 0);
        try {
            $customer = $this->customers->getById($customerId);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No customer with id %1.', $customerId));
        }
        $address = $this->cleanAddress((array)($in['address'] ?? []), (string)$customer->getFirstname(), (string)$customer->getLastname());
        $params = ['customer_id' => $customerId, 'address' => $address,
            'default_billing' => (bool)($in['default_billing'] ?? false), 'default_shipping' => (bool)($in['default_shipping'] ?? false)];
        $defaults = array_keys(array_filter(['billing' => $params['default_billing'], 'shipping' => $params['default_shipping']]));
        $lines = [
            sprintf('Adds an address to customer #%d: %s.', $customerId, $this->describe($address)),
            $defaults ? 'It becomes the default ' . implode(' and ', $defaults) . ' address.' : 'The default addresses stay as they are.',
            'Revert deletes the address again while it is unchanged.',
        ];
        return $this->prepared('add', $params, $lines, sprintf('Add address to customer #%d', $customerId), (string)$customerId, 'deletes the address again if unchanged');
    }

    public function execute(array $payload): mixed
    {
        $p = (array)$payload['params'];
        if ($this->kind === 'address') {
            $address = $this->newAddress((array)$p['address'])->setCustomerId((int)$p['customer_id'])
                ->setIsDefaultBilling((bool)$p['default_billing'])->setIsDefaultShipping((bool)$p['default_shipping']);
            $id = (int)$this->addresses->save($address)->getId();
            return ['address_id' => $id, 'snapshot' => CustomerAddressTarget::values($this->addresses->getById($id))];
        }
        $criteria = $this->searchCriteriaBuilder->addFilter('email', $p['email'])->addFilter('website_id', $p['website_id'])->create();
        if ($this->customers->getList($criteria)->getTotalCount() > 0) {
            throw new LocalizedException(__('A customer of this website uses that email now; nothing was created.'));
        }
        $customer = $this->customerFactory->create();
        $customer->setFirstname($p['firstname'])->setLastname($p['lastname'])->setEmail($p['email'])->setWebsiteId((int)$p['website_id'])
            ->setStoreId((int)$this->storeManager->getWebsite((int)$p['website_id'])->getDefaultStore()->getId());
        if ($p['group_id'] !== null) {
            $customer->setGroupId((int)$p['group_id']);
        }
        if ($p['dob'] !== null) {
            $customer->setDob($p['dob']);
        }
        if ($p['address']) {
            $customer->setAddresses([$this->newAddress((array)$p['address'])->setIsDefaultBilling(true)->setIsDefaultShipping(true)]);
        }
        $saved = $this->customers->save($customer);
        return ['customer_id' => (int)$saved->getId(), 'snapshot' => $this->customerSnapshot((int)$saved->getId())];
    }

    public function revertAction(array $payload, mixed $result = null): mixed
    {
        if ($this->kind === 'address') {
            $id = (int)($result['address_id'] ?? 0);
            try {
                $now = CustomerAddressTarget::values($this->addresses->getById($id));
            } catch (NoSuchEntityException) {
                return ['note' => sprintf('Address #%d was already deleted.', $id)];
            }
            if ($now != (array)($result['snapshot'] ?? [])) {
                throw new LocalizedException(__('Address #%1 was changed after it was added. It is kept; delete it in the admin if needed.', $id));
            }
            $this->addresses->deleteById($id);
            return ['note' => sprintf('Address #%d deleted.', $id)];
        }
        $id = (int)($result['customer_id'] ?? 0);
        try {
            $customer = $this->customers->getById($id);
        } catch (NoSuchEntityException) {
            return ['note' => sprintf('Customer #%d was already deleted.', $id)];
        }
        if ($this->customerSnapshot($id) != (array)($result['snapshot'] ?? [])) {
            throw new LocalizedException(__('Customer #%1 was changed after it was created. It is kept; delete it in the admin if needed.', $id));
        }
        $orders = $this->orders->getList($this->searchCriteriaBuilder->addFilter('customer_id', $id)->setPageSize(1)->create())->getTotalCount();
        if ($orders > 0) {
            throw new LocalizedException(__('Customer #%1 has orders, so the account is kept.', $id));
        }
        $this->customers->deleteById($id);
        return ['note' => sprintf('Customer #%d deleted.', $id)];
    }

    /** What "unchanged since creation" compares: the account fields and its addresses (not updated_at, which an edit and its Revert both move). */
    private function customerSnapshot(int $id): array
    {
        $c = $this->customers->getById($id);
        $addresses = array_map(fn($a) => CustomerAddressTarget::values($a), (array)$c->getAddresses());
        return ['firstname' => $c->getFirstname(), 'lastname' => $c->getLastname(), 'email' => $c->getEmail(), 'group_id' => (int)$c->getGroupId(),
            'dob' => $c->getDob(), 'website_id' => (int)$c->getWebsiteId(), 'addresses' => $addresses];
    }

    private function cleanAddress(array $a, string $first, string $last): array
    {
        foreach (self::ADDRESS_REQUIRED as $field) {
            if (trim((string)(is_array($a[$field] ?? null) ? implode("\n", $a[$field]) : ($a[$field] ?? ''))) === '') {
                throw new LocalizedException(__('The address needs %1.', implode(', ', self::ADDRESS_REQUIRED)));
            }
        }
        return [
            'firstname' => trim((string)($a['firstname'] ?? '')) ?: $first,
            'lastname' => trim((string)($a['lastname'] ?? '')) ?: $last,
            'company' => isset($a['company']) && $a['company'] !== '' ? (string)$a['company'] : null,
            'street' => is_array($a['street']) ? implode("\n", array_map('strval', $a['street'])) : (string)$a['street'],
            'city' => (string)$a['city'],
            'region' => isset($a['region']) && $a['region'] !== '' ? (string)$a['region'] : null,
            'region_id' => isset($a['region_id']) ? (int)$a['region_id'] : null,
            'postcode' => isset($a['postcode']) && $a['postcode'] !== '' ? (string)$a['postcode'] : null,
            'country_id' => strtoupper((string)$a['country_id']),
            'telephone' => (string)$a['telephone'],
        ];
    }

    private function newAddress(array $a): AddressInterface
    {
        $address = $this->addressFactory->create();
        $address->setRegion($this->regionFactory->create()->setRegion($a['region'])->setRegionId($a['region_id']));
        CustomerAddressTarget::fill($address, array_diff_key($a, ['region' => 1]));
        return $address;
    }

    private function describe(array $a): string
    {
        return implode(', ', array_filter([str_replace("\n", ' ', $a['street']), $a['postcode'], $a['city'], $a['region'], $a['country_id']]));
    }

    private function prepared(string $action, array $params, array $lines, string $label, string $ref, string $undo): array
    {
        return [
            'ref' => mb_substr($ref, 0, 200),
            'label' => mb_substr($label, 0, 250),
            'payload' => ['action' => $action, 'params' => $params, 'what_happens' => $lines, 'warnings' => [], 'undo' => $undo],
            'warnings' => [],
        ];
    }
}
