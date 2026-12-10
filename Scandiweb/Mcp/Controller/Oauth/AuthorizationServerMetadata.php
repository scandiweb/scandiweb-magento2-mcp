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

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use Scandiweb\Mcp\Service\Discovery;
use Scandiweb\Mcp\Service\EndpointGuard;

/**
 * /.well-known/oauth-authorization-server (RFC 8414).
 */
class AuthorizationServerMetadata implements HttpGetActionInterface
{
    public function __construct(
        private JsonFactory $jsonFactory,
        private Discovery $discovery,
        private EndpointGuard $guard
    ) {
    }

    public function execute(): ResultInterface
    {
        $result = $this->jsonFactory->create();

        // Also reachable as /mcp/oauth/<action>, so the gate lives here and not only in the router.
        $status = $this->guard->check();
        if ($status !== null) {
            return $result->setHttpResponseCode($status)->setData([
                'error' => $status === EndpointGuard::STATUS_DISABLED ? 'not_found' : 'access_denied',
            ]);
        }

        return $result->setData($this->discovery->authorizationServer());
    }
}
