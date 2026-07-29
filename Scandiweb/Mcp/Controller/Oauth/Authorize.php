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
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;

/**
 * GET /mcp/oauth/authorize — public authorization entry point. Forwards to the
 * admin-area consent controller, so authentication is Magento's admin login and
 * the authorizing identity is a real admin user.
 */
class Authorize implements HttpGetActionInterface
{
    public function __construct(
        private RequestInterface $request,
        private RedirectFactory $redirectFactory,
        private BackendHelper $backendHelper
    ) {
    }

    public function execute(): ResultInterface
    {
        $params   = $this->request->getParams();
        $adminUrl = $this->backendHelper->getUrl('scandiweb_mcp/oauth/authorize') . '?' . http_build_query($params);

        return $this->redirectFactory->create()->setUrl($adminUrl);
    }
}
