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

/**
 * /.well-known/oauth-authorization-server (RFC 8414).
 */
class AuthorizationServerMetadata implements HttpGetActionInterface
{
    public function __construct(
        private JsonFactory $jsonFactory,
        private Discovery $discovery
    ) {
    }

    public function execute(): ResultInterface
    {
        return $this->jsonFactory->create()->setData($this->discovery->authorizationServer());
    }
}
