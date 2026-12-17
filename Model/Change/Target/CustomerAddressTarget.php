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
use Magento\Customer\Api\Data\AddressInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

/**
 * One existing customer address by address id. Street lines are one text joined by new lines. The default billing /
 * shipping flags are not fields here: Magento cannot clear them again, so Revert could not put them back.
 */
class CustomerAddressTarget implements \Scandiweb\Mcp\Model\Change\TargetInterface
{
    public const TYPE = 'customer_address';
    public const FIELDS = [
        'firstname' => 'string', 'lastname' => 'string', 'company' => 'text', 'street' => 'string', 'city' => 'string',
        'region' => 'text', 'region_id' => 'number', 'postcode' => 'text', 'country_id' => 'string', 'telephone' => 'text',
    ];

    public function __construct(
        private readonly AddressRepositoryInterface $addresses
    ) {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return CustomerTarget::ACL;
    }

    public function getFields(): array
    {
        return self::FIELDS;
    }

    public function load(string $ref, ?int $storeId): array
    {
        $address = $this->address((int)$ref);
        return [
            'label' => sprintf('Address #%d of customer #%d', $address->getId(), $address->getCustomerId()),
            'values' => self::values($address),
        ];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $address = $this->address((int)$ref);
        self::fill($address, $values);
        $this->addresses->save($address);
    }

    /** @return array<string, mixed> the address fields (without the default flags) */
    public static function values(AddressInterface $address): array
    {
        return [
            'firstname' => $address->getFirstname(),
            'lastname' => $address->getLastname(),
            'company' => $address->getCompany(),
            'street' => implode("\n", (array)$address->getStreet()),
            'city' => $address->getCity(),
            'region' => $address->getRegion()?->getRegion(),
            'region_id' => $address->getRegionId() ? (float)$address->getRegionId() : null,
            'postcode' => $address->getPostcode(),
            'country_id' => $address->getCountryId(),
            'telephone' => $address->getTelephone(),
        ];
    }

    public static function fill(AddressInterface $address, array $values): void
    {
        foreach ($values as $field => $value) {
            match ($field) {
                'firstname' => $address->setFirstname((string)$value),
                'lastname' => $address->setLastname((string)$value),
                'company' => $address->setCompany($value === null ? null : (string)$value),
                'street' => $address->setStreet(array_values(array_filter(array_map('trim', preg_split('/\R/', (string)$value) ?: []), 'strlen'))),
                'city' => $address->setCity((string)$value),
                'region' => $address->getRegion()
                    ? $address->getRegion()->setRegion($value === null ? null : (string)$value)
                    : null,
                'region_id' => $address->setRegionId($value === null ? null : (int)$value),
                'postcode' => $address->setPostcode($value === null ? null : (string)$value),
                'country_id' => $address->setCountryId(strtoupper((string)$value)),
                'telephone' => $address->setTelephone($value === null ? null : (string)$value),
                default => null,
            };
        }
    }

    private function address(int $id): AddressInterface
    {
        try {
            return $this->addresses->getById($id);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No customer address with id %1.', $id));
        }
    }
}
