<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Observer;

use Magento\Backend\Model\Auth\Session as AuthSession;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\Action\AbstractAction;
use Magento\Framework\App\ActionFlag;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Scandiweb\Mcp\Service\PendingAuthorization;

/**
 * Sends an admin who had to log in on the way to the consent screen back to it.
 * See {@see PendingAuthorization} for why Magento does not do this itself.
 *
 * Does nothing unless a request is waiting in the session. It only acts on an
 * ordinary page load by a logged-in admin, and stays out of the way of anything
 * else that is redirecting them (two-factor authentication, a forced password
 * change): the request stays in the session until the consent screen is shown.
 */
class ResumeAuthorization implements ObserverInterface
{
    private const CONSENT_ROUTE = 'scandiweb_mcp/oauth/authorize';

    /** Pages the admin must be able to finish before being sent anywhere else. */
    private const SKIP_ACTIONS = '/\A(tfa_|scandiweb_mcp_oauth_|adminhtml_auth_|adminhtml_system_account_)/';

    public function __construct(
        private PendingAuthorization $pending,
        private AuthSession $authSession,
        private UrlInterface $url,
        private ActionFlag $actionFlag
    ) {
    }

    public function execute(Observer $observer): void
    {
        if (!$this->pending->exists() || !$this->authSession->isLoggedIn()) {
            return;
        }

        $request = $observer->getEvent()->getData('request');
        $action  = $observer->getEvent()->getData('controller_action');
        if (!$request instanceof Http || !$action instanceof AbstractAction) {
            return;
        }
        if (!$request->isGet() || $request->isAjax()) {
            return;
        }
        if (preg_match(self::SKIP_ACTIONS, (string)$request->getFullActionName())) {
            return;
        }
        // Another observer is already redirecting this request (for example to 2FA).
        if ($this->actionFlag->get('', ActionInterface::FLAG_NO_DISPATCH)) {
            return;
        }

        $params = $this->pending->resume();
        if ($params === null) {
            return;
        }

        $action->getResponse()->setRedirect($this->url->getUrl(self::CONSENT_ROUTE, ['_query' => $params]));
        $this->actionFlag->set('', ActionInterface::FLAG_NO_DISPATCH, true);
        $this->actionFlag->set('', ActionInterface::FLAG_NO_POST_DISPATCH, true);
    }
}
