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
use Magento\Framework\App\ActionFlag;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\Request\Http as Request;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Scandiweb\Mcp\Model\OAuth\PendingConsentCookie;

/**
 * The admin is logging in on the consent URL, or Magento_TwoFactorAuth already redirected away from it. Remember
 * the request so it resumes afterwards. Merely opening the URL logged out is not enough: a link sent to an admin
 * would otherwise lead their next, unrelated login to someone else's consent screen.
 */
class RememberPendingConsent implements ObserverInterface
{
    public function __construct(
        private readonly Request $request,
        private readonly AuthSession $authSession,
        private readonly ActionFlag $actionFlag,
        private readonly PendingConsentCookie $pendingConsent
    ) {
    }

    public function execute(Observer $observer): void
    {
        $id = (string)$this->request->getParam('request');
        $waiting = $this->authSession->isLoggedIn()
            ? (bool)$this->actionFlag->get('', ActionInterface::FLAG_NO_DISPATCH)
            : $this->request->isPost() && $this->request->getPost('login');
        if ($id !== '' && $waiting) {
            $this->pendingConsent->remember($id);
        }
    }
}
