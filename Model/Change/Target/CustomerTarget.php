<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Scandiweb\Mcp\Model\Change\CheckingTargetInterface;
use Scandiweb\Mcp\Model\Change\ValidatingTargetInterface;

/**
 * One customer account's own fields (name, email, group, date of birth) by customer id, saved through the customer
 * repository like the admin customer form. Addresses have their own tool.
 */
class CustomerTarget implements ValidatingTargetInterface, CheckingTargetInterface
{
    public const TYPE = 'customer';
    public const ACL = 'Magento_Customer::manage';
    private const FIELDS = ['firstname' => 'string', 'lastname' => 'string', 'email' => 'string', 'group_id' => 'option', 'dob' => 'date', 'newsletter' => 'bool'];
    private const SUBSCRIPTIONS = 'Magento\\Newsletter\\Model\\SubscriptionManagerInterface';
    private const SUBSCRIBER = 'Magento\\Newsletter\\Model\\SubscriberFactory';

    private int $loadedId = 0;

    public function __construct(
        private readonly CustomerRepositoryInterface $customers,
        private readonly GroupRepositoryInterface $groups,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder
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
        $customer = $this->customer((int)$ref);
        $this->loadedId = (int)$customer->getId();
        return [
            'label' => sprintf('Customer #%d', $customer->getId()),
            'values' => [
                'firstname' => $customer->getFirstname(),
                'lastname' => $customer->getLastname(),
                'email' => $customer->getEmail(),
                'group_id' => (string)$customer->getGroupId(),
                'dob' => $customer->getDob() ? substr((string)$customer->getDob(), 0, 10) : null,
                'newsletter' => $this->subscribed($customer),
            ],
        ];
    }

    public function validateValue(string $field, mixed $value): mixed
    {
        return match ($field) {
            'email' => filter_var(trim((string)$value), FILTER_VALIDATE_EMAIL) ?: throw new LocalizedException(__('"%1" is not a valid email address.', (string)$value)),
            'group_id' => $this->group((string)$value),
            'newsletter' => interface_exists(self::SUBSCRIPTIONS) ? (bool)$value : throw new LocalizedException(__('The Newsletter module is not enabled on this store.')),
            default => $value,
        };
    }

    public function check(array $resulting, array $changed): array
    {
        if (isset($changed['email']) && $this->loadedId) {
            $websiteId = (int)$this->customer($this->loadedId)->getWebsiteId();
            $criteria = $this->searchCriteriaBuilder->addFilter('email', $changed['email'])->addFilter('website_id', $websiteId)->create();
            foreach ($this->customers->getList($criteria)->getItems() as $other) {
                if ((int)$other->getId() !== $this->loadedId) {
                    throw new LocalizedException(__('Another customer of this website already uses that email.'));
                }
            }
            return ['The customer signs in with the new email from now on; Magento does not email them about this change.'];
        }
        if (isset($changed['newsletter'])) {
            return [$changed['newsletter']
                ? 'Subscribes the customer to the newsletter. Magento may email a confirmation, depending on the newsletter settings.'
                : 'Unsubscribes the customer from the newsletter. Magento may email an unsubscribe notice, depending on the newsletter settings.'];
        }
        return [];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $customer = $this->customer((int)$ref);
        if (array_key_exists('newsletter', $values)) {
            $manager = ObjectManager::getInstance()->get(self::SUBSCRIPTIONS);
            $store = (int)$customer->getStoreId();
            $values['newsletter'] ? $manager->subscribeCustomer((int)$customer->getId(), $store) : $manager->unsubscribeCustomer((int)$customer->getId(), $store);
            unset($values['newsletter']);
            if (!$values) {
                return;
            }
            $customer = $this->customer((int)$ref);
        }
        foreach ($values as $field => $value) {
            match ($field) {
                'firstname' => $customer->setFirstname((string)$value),
                'lastname' => $customer->setLastname((string)$value),
                'email' => $customer->setEmail((string)$value),
                'group_id' => $customer->setGroupId((int)$value),
                'dob' => $customer->setDob($value === null ? null : (string)$value),
                default => throw new LocalizedException(__('%1 cannot be changed.', $field)),
            };
        }
        $this->customers->save($customer);
    }

    /** Group id by id or code ("Wholesale"). */
    public function group(string $given): string
    {
        $all = [];
        foreach ($this->groups->getList($this->searchCriteriaBuilder->create())->getItems() as $group) {
            $all[(string)$group->getId()] = (string)$group->getCode();
        }
        if (isset($all[$given])) {
            return $given;
        }
        $id = array_search(mb_strtolower(trim($given)), array_map('mb_strtolower', $all), true);
        return $id !== false ? (string)$id : throw new LocalizedException(__('"%1" is not a customer group. Groups: %2.', $given,
            implode(', ', array_map(fn($i, $c) => "$c ($i)", array_keys($all), $all))));
    }

    private function subscribed(\Magento\Customer\Api\Data\CustomerInterface $customer): ?bool
    {
        if (!class_exists(self::SUBSCRIBER)) {
            return null;
        }
        return (bool)ObjectManager::getInstance()->get(self::SUBSCRIBER)->create()
            ->loadByCustomer((int)$customer->getId(), (int)$customer->getWebsiteId())->isSubscribed();
    }

    private function customer(int $id): \Magento\Customer\Api\Data\CustomerInterface
    {
        try {
            return $this->customers->getById($id);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No customer with id %1.', $id));
        }
    }
}
