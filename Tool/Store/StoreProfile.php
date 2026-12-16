<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Store;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Compat\CompatReport;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Magento\User\Model\ResourceModel\User as UserResource;
use Magento\User\Model\UserFactory;

class StoreProfile implements RoleScopedToolInterface
{
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly ProductMetadataInterface $productMetadata,
        private readonly AdminScope $adminScope,
        private readonly CompatReport $compat,
        private readonly McpTokenUserContext $userContext,
        private readonly UserFactory $userFactory,
        private readonly UserResource $userResource
    ) {
    }

    public function toolName(): string
    {
        return 'store_info';
    }

    public function toolTitle(): string
    {
        return 'Store information';
    }

    public function aiGuidance(): string
    {
        return 'Which admin this connection works as (connected_as: username, role), websites, store views, base currencies, locales, the Magento version and edition, and compatibility: which optional '
            . 'features this store has, which tools it does not offer and why, and notices (update available, untested Magento version). '
            . 'Call this first to learn store codes and currencies; when the user asks for something you have no tool for, check compatibility.tools_not_available.';
    }

    public function argumentsSchema(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
    }

    public function requiredPermission(): string
    {
        return 'Magento_Backend::store';
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $scope = $this->adminScope->current();
        $websites = [];
        foreach ($this->storeManager->getWebsites() as $website) {
            if (!$scope->hasWebsite((int)$website->getId())) {
                continue;
            }
            $stores = [];
            foreach ($this->storeManager->getStores() as $store) {
                if ((int)$store->getWebsiteId() !== (int)$website->getId() || !$scope->hasStore((int)$store->getId())) {
                    continue;
                }
                $stores[] = [
                    'id' => (int)$store->getId(),
                    'code' => $store->getCode(),
                    'name' => $store->getName(),
                    'active' => (bool)$store->getIsActive(),
                    'locale' => $this->scopeConfig->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $store->getId()),
                    'currency' => $store->getCurrentCurrencyCode(),
                    'base_url' => $store->getBaseUrl(),
                ];
            }
            $websites[] = [
                'id' => (int)$website->getId(),
                'code' => $website->getCode(),
                'name' => $website->getName(),
                'base_currency' => $website->getBaseCurrencyCode(),
                'stores' => $stores,
            ];
        }
        return ToolOutcome::ok([
            'magento' => $this->productMetadata->getName() . ' ' . $this->productMetadata->getEdition() . ' ' . $this->productMetadata->getVersion(),
            'connected_as' => $this->connectedAs(),
            'websites' => $websites,
            'compatibility' => $this->compat->summary(),
        ] + ($scope->isRestricted() ? ['role_scope' => $scope->describe() + [
            'note' => 'Your admin role is limited to these websites/store views; other websites are hidden and cannot be changed.',
        ]] : []));
    }

    /** The admin this connection works as, so the user can see whose rights the AI has. */
    private function connectedAs(): ?array
    {
        $identity = $this->userContext->getIdentity();
        if (!$identity) {
            return null;
        }
        $user = $this->userFactory->create();
        $this->userResource->load($user, (int)$identity['admin_user_id']);
        $role = $user->getId() ? $user->getRole() : null;
        return [
            'admin_user_id' => (int)$identity['admin_user_id'],
            'username' => $user->getId() ? (string)$user->getUserName() : null,
            'name' => $user->getId() ? trim($user->getFirstName() . ' ' . $user->getLastName()) : null,
            'role' => $role && $role->getId() ? (string)$role->getRoleName() : null,
            'client_id' => (string)$identity['client_id'],
            'scope' => (string)$identity['scope'],
        ];
    }
}
