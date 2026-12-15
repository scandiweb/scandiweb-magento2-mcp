<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\WellKnown;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\OAuth\Urls;

class ProtectedResource implements HttpGetActionInterface
{
    public function __construct(
        private readonly JsonFactory $jsonFactory,
        private readonly Urls $urls,
        private readonly Config $config
    ) {
    }

    public function execute(): Json
    {
        $result = $this->jsonFactory->create();
        if (!$this->config->isServerEnabled()) {
            return $result->setHttpResponseCode(404)->setData(['error' => 'not_found']);
        }
        return $result->setHeader('Cache-Control', 'public, max-age=300', true)->setData([
            'resource' => $this->urls->getResource(),
            'authorization_servers' => [$this->urls->getIssuer()],
            'scopes_supported' => Urls::SCOPES,
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'Scandiweb AI Connector for Magento',
        ]);
    }
}
