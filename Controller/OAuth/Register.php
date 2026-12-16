<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\OAuth;

use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\OAuth\DynamicRegistration;

class Register implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly JsonFactory $jsonFactory,
        private readonly DynamicRegistration $registration,
        private readonly RemoteAddress $remoteAddress,
        private readonly Config $config
    ) {
    }

    public function execute(): Json
    {
        $result = $this->jsonFactory->create()->setHeader('Cache-Control', 'no-store', true);
        if (!$this->config->isServerEnabled() || !$this->config->isDcrEnabled()) {
            return $result->setHttpResponseCode(404)->setData(['error' => 'not_found']);
        }
        $metadata = json_decode((string)$this->request->getContent(), true);
        if (!is_array($metadata)) {
            return $result->setHttpResponseCode(400)->setData(['error' => 'invalid_client_metadata', 'error_description' => 'Send the client metadata as a JSON object.']);
        }
        $outcome = $this->registration->register($metadata, (string)$this->remoteAddress->getRemoteAddress());
        return $result->setHttpResponseCode($outcome['status'])->setData($outcome['body']);
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        // RFC 7591 endpoint, called server-to-server by the AI app; no browser session involved.
        return true;
    }
}
