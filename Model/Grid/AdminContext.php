<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Grid;

use Magento\Backend\Model\Auth\Session as AuthSession;
use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\Framework\App\AreaList;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\State;
use Magento\Framework\Config\ScopeInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Session\SessionStartChecker;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\User\Model\UserFactory;
use Laminas\Stdlib\Parameters;

/**
 * Runs code the way an admin page runs: adminhtml configuration, plugins and theme, and this admin's own role.
 * It has its own object manager, because Magento caches grid definitions without the area: building a grid inside the REST
 * area could store a wrong definition for the real admin, and switching the area mid-request breaks plugins.
 */
class AdminContext
{
    /**
     * @param array<string, mixed> $params request parameters the grid sees
     * @param callable(ObjectManagerInterface): mixed $callback must return plain data, not objects
     * @throws LocalizedException
     */
    public function run(int $adminUserId, array $params, callable $callback): mixed
    {
        $outer = ObjectManager::getInstance();
        $renderer = Phrase::getRenderer();
        try {
            $inner = Bootstrap::createObjectManagerFactory(BP, $_SERVER)->create($_SERVER);
            $inner->get(State::class)->setAreaCode(Area::AREA_ADMINHTML);
            $inner->get(ScopeInterface::class)->setCurrentScope(Area::AREA_ADMINHTML);
            $area = $inner->get(AreaList::class)->getArea(Area::AREA_ADMINHTML);
            $area->load(Area::PART_CONFIG);
            $inner->configure(['preferences' => [SessionStartChecker::class => NoSession::class]]);
            $this->prepareRequest($inner->get(HttpRequest::class), $params);
            $inner->get(StoreManagerInterface::class)->setCurrentStore(Store::DEFAULT_STORE_ID);
            $area->load(Area::PART_DESIGN);
            $this->signIn($inner, $adminUserId);
            return $callback($inner);
        } finally {
            ObjectManager::setInstance($outer);
            Phrase::setRenderer($renderer);
        }
    }

    private function prepareRequest(HttpRequest $request, array $params): void
    {
        $request->setQuery(new Parameters());
        $request->setPost(new Parameters());
        $request->setContent('');
        $request->clearParams();
        $request->setParams($params);
    }

    private function signIn(ObjectManagerInterface $inner, int $adminUserId): void
    {
        $user = $inner->get(UserFactory::class)->create()->load($adminUserId);
        if (!$user->getId() || (int)$user->getIsActive() !== 1) {
            throw new LocalizedException(__('This admin account is not active.'));
        }
        $session = $inner->get(AuthSession::class);
        $session->setUser($user);
        $session->setAcl($inner->get(AclBuilder::class)->getAcl());
    }
}
