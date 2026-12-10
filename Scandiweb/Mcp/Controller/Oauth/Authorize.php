<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\Oauth;

use Magento\Backend\Helper\Data as BackendHelper;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Scandiweb\Mcp\Service\AuthorizationRequestValidator;
use Scandiweb\Mcp\Service\EndpointGuard;

/**
 * GET /mcp/oauth/authorize — public authorization entry point. Forwards to the
 * admin-area consent controller, so authentication is Magento's admin login and
 * the authorizing identity is a real admin user. Nothing is decided here: the
 * request is validated again on the consent screen, behind the admin login.
 *
 * The redirect necessarily contains the admin URL, so a request is only forwarded
 * once it names a registered client and its registered redirect URI. That keeps
 * the admin path away from blind scanners; it is not a secret from anyone who
 * registers a client first, which the README says.
 */
class Authorize implements HttpGetActionInterface
{
    public function __construct(
        private RequestInterface $request,
        private RedirectFactory $redirectFactory,
        private RawFactory $rawFactory,
        private BackendHelper $backendHelper,
        private EndpointGuard $guard,
        private AuthorizationRequestValidator $requestValidator
    ) {
    }

    public function execute(): ResultInterface
    {
        $status = $this->guard->check();
        if ($status !== null) {
            return $this->rawFactory->create()->setHttpResponseCode($status);
        }

        $validated = $this->requestValidator->validate($this->request->getParams());
        if ($validated['error'] !== null) {
            $result = $this->rawFactory->create()->setHttpResponseCode(400);
            $result->setHeader('Content-Type', 'text/plain; charset=utf-8', true);

            return $result->setContents($validated['error']);
        }

        // Forward only the OAuth parameters, never arbitrary query input.
        $params   = array_filter($validated['params'], static fn($value) => $value !== '');
        $adminUrl = $this->backendHelper->getUrl('scandiweb_mcp/oauth/authorize') . '?' . http_build_query($params);

        return $this->redirectFactory->create()->setUrl($adminUrl);
    }
}
