<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Plugin\Backend;

use Magento\Backend\Model\Url;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Scandiweb\Mcp\Model\OAuth\PendingAuthorization;

/**
 * With admin secret keys on, Magento sends a freshly logged-in admin to the startup page, dropping the
 * pending consent. The login form posts to the consent URL, so the request id is still in the query here;
 * it is copied to an admin-domain cookie so it also survives the 2FA step.
 */
class ResumeConsentAfterLogin
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly CookieManagerInterface $cookieManager,
        private readonly CookieMetadataFactory $cookieMetadataFactory,
        private readonly PendingAuthorization $pending
    ) {
    }

    public function afterGetStartupPageUrl(Url $subject, string $result): string
    {
        $fromQuery = (string)$this->request->getParam('request');
        $id = $fromQuery ?: (string)$this->cookieManager->getCookie(PendingAuthorization::COOKIE);
        if ($id === '' || $this->pending->load($id) === null) {
            return $result;
        }
        if ($fromQuery !== '') {
            $this->cookieManager->setPublicCookie(
                PendingAuthorization::COOKIE,
                $id,
                $this->cookieMetadataFactory->createPublicCookieMetadata()
                    ->setDuration(600)->setPath('/')->setHttpOnly(true)->setSameSite('Lax')
            );
        }
        return 'scandiweb_mcp/oauth/authorize';
    }
}
