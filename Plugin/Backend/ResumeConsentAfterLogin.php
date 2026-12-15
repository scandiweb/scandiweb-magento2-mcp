<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Plugin\Backend;

use Magento\Backend\Model\Url;
use Magento\Framework\AuthorizationInterface;
use Scandiweb\Mcp\Controller\Adminhtml\OAuth\Authorize;
use Scandiweb\Mcp\Model\OAuth\PendingConsentCookie;

/**
 * After the login form (with admin secret keys on) and after 2FA, Magento sends the admin to the startup page,
 * dropping the consent URL. While a remembered consent is pending, the startup page is that consent screen,
 * with the request id in the URL. The cookie is cleared when the screen is shown, so this happens once.
 */
class ResumeConsentAfterLogin
{
    public function __construct(
        private readonly PendingConsentCookie $pendingConsent,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    public function afterGetStartupPageUrl(Url $subject, string $result): string
    {
        $id = $this->pendingConsent->pendingId();
        if ($id === null || !$this->authorization->isAllowed(Authorize::ADMIN_RESOURCE)) {
            return $result;
        }
        return 'scandiweb_mcp/oauth/authorize/request/' . $id;
    }
}
