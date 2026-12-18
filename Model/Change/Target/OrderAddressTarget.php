<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Api\OrderAddressRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Scandiweb\Mcp\Model\Acl\RoleScope;
use Scandiweb\Mcp\Model\Change\CheckingTargetInterface;
use Scandiweb\Mcp\Model\Change\RoleScopedTargetInterface;

/**
 * The billing or shipping address of an order, by order address id: saved like the admin "Edit" address form
 * (repository save, then admin_sales_order_address_update so the order grid follows). Invoices, shipments and
 * credit memos already made keep the address they were made with.
 */
class OrderAddressTarget implements CheckingTargetInterface, RoleScopedTargetInterface
{
    public const TYPE = 'order_address';
    public const ACL = 'Magento_Sales::actions_edit';
    public const FIELDS = [
        'firstname' => 'string', 'lastname' => 'string', 'company' => 'text', 'street' => 'string', 'city' => 'string',
        'region' => 'text', 'region_id' => 'number', 'postcode' => 'text', 'country_id' => 'string', 'telephone' => 'text', 'email' => 'text',
    ];

    public function __construct(
        private readonly OrderAddressRepositoryInterface $addresses,
        private readonly OrderRepositoryInterface $orders,
        private readonly EventManager $events,
        private readonly \Magento\Sales\Model\OrderFactory $orderFactory
    ) {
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
        return self::FIELDS;
    }

    public function load(string $ref, ?int $storeId): array
    {
        $address = $this->address((int)$ref);
        $order = $this->orders->get((int)$address->getParentId());
        return [
            'label' => sprintf('%s address of order #%s', ucfirst((string)$address->getAddressType()), $order->getIncrementId()),
            'values' => [
                'firstname' => $address->getFirstname(),
                'lastname' => $address->getLastname(),
                'company' => $address->getCompany(),
                'street' => implode("\n", (array)$address->getStreet()),
                'city' => $address->getCity(),
                'region' => $address->getRegion(),
                'region_id' => $address->getRegionId() ? (float)$address->getRegionId() : null,
                'postcode' => $address->getPostcode(),
                'country_id' => $address->getCountryId(),
                'telephone' => $address->getTelephone(),
                'email' => $address->getEmail(),
            ],
        ];
    }

    public function check(array $resulting, array $changed): array
    {
        if (isset($changed['email']) && !filter_var((string)$changed['email'], FILTER_VALIDATE_EMAIL)) {
            throw new LocalizedException(__('"%1" is not a valid email address.', (string)$changed['email']));
        }
        return ['Only the order changes: invoices, shipments and credit memos already made keep their address, and the customer is not emailed.'];
    }

    public function assertInScope(RoleScope $scope, string $ref, ?int $storeId, array $values): void
    {
        $order = $this->orders->get((int)$this->address((int)$ref)->getParentId());
        if (!$scope->hasStore((int)$order->getStoreId())) {
            throw new LocalizedException(__('Order #%1 belongs to a store view your admin role may not access.', $order->getIncrementId()));
        }
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $address = $this->address((int)$ref);
        foreach ($values as $field => $value) {
            match ($field) {
                'street' => $address->setStreet(array_values(array_filter(array_map('trim', preg_split('/\R/', (string)$value) ?: []), 'strlen'))),
                'region_id' => $address->setRegionId($value === null ? null : (int)$value),
                'country_id' => $address->setCountryId(strtoupper((string)$value)),
                default => $address->setData($field, $value === null ? null : (string)$value),
            };
        }
        $this->addresses->save($address);
        $this->events->dispatch('admin_sales_order_address_update', ['order_id' => $address->getParentId()]);
    }

    /** Order address id of an order's billing or shipping address. */
    public function idFor(string $incrementId, string $type): int
    {
        $order = $this->orderByIncrement($incrementId);
        $address = $type === 'billing' ? $order->getBillingAddress() : $order->getShippingAddress();
        if (!$address || !$address->getId()) {
            throw new LocalizedException(__('Order #%1 has no %2 address (a virtual order has no shipping address).', $incrementId, $type));
        }
        return (int)$address->getId();
    }

    private function orderByIncrement(string $incrementId): \Magento\Sales\Model\Order
    {
        $order = $this->orderFactory->create()->loadByIncrementId($incrementId);
        if (!$order->getId()) {
            throw new LocalizedException(__('No order #%1.', $incrementId));
        }
        return $order;
    }

    private function address(int $id): OrderAddressInterface
    {
        try {
            return $this->addresses->get($id);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No order address with id %1.', $id));
        }
    }
}
