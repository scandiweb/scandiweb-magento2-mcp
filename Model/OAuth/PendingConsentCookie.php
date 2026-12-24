<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\OAuth;

use Magento\Framework\App\Request\Http as Request;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\CookieManagerInterface;

/**
 * Carries a pending consent across the admin login and 2FA screens, which drop the consent URL.
 * Set only when the consent screen was asked for but not shown; cleared as soon as it is shown or answered.
 */
class PendingConsentCookie
{
    public function __construct(
        private readonly CookieManagerInterface $cookieManager,
        private readonly CookieMetadataFactory $cookieMetadataFactory,
        private readonly PendingAuthorization $pending,
        private readonly Request $request
    ) {
    }

    public function remember(string $id): void
    {
        if ($this->pending->load($id) === null) {
            return;
        }
        $this->cookieManager->setPublicCookie(
            PendingAuthorization::COOKIE,
            $id,
            $this->cookieMetadataFactory->createPublicCookieMetadata()
                ->setDuration(PendingAuthorization::TTL)->setPath('/')->setHttpOnly(true)->setSameSite('Lax')
                ->setSecure($this->request->isSecure())
        );
    }

    /**
     * The remembered request id, if that request still exists; a stale cookie is cleared.
     */
    public function pendingId(): ?string
    {
        // The login on the consent URL itself: the cookie is only being set in this response.
        if ($this->request->isPost() && $this->request->getFullActionName() === 'scandiweb_mcp_oauth_authorize') {
            $id = (string)$this->request->getParam('request');
            if ($id !== '' && $this->pending->load($id) !== null) {
                return $id;
            }
        }
        $id = (string)$this->cookieManager->getCookie(PendingAuthorization::COOKIE);
        if ($id === '') {
            return null;
        }
        if ($this->pending->load($id) === null) {
            $this->forget();
            return null;
        }
        return $id;
    }

    public function forget(): void
    {
        if ($this->cookieManager->getCookie(PendingAuthorization::COOKIE) !== null) {
            $this->cookieManager->deleteCookie(
                PendingAuthorization::COOKIE,
                $this->cookieMetadataFactory->createCookieMetadata()->setPath('/')
            );
        }
    }
}
