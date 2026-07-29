<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\Adminhtml\Oauth;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Scandiweb\Mcp\Service\OAuthStorage;

/**
 * Handles the admin's Approve/Deny decision: on approve, issues a one-time
 * authorization code and redirects back to the client's redirect_uri.
 */
class AuthorizePost extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Scandiweb_Mcp::mcp';

    public function __construct(
        Context $context,
        private OAuthStorage $storage
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $p        = $this->getRequest()->getParams();
        $redirect = (string)($p['redirect_uri'] ?? '');
        $state    = (string)($p['state'] ?? '');
        $redirectResult = $this->resultRedirectFactory->create();

        $client = $this->storage->getClient((string)($p['client_id'] ?? ''));
        if ($client === null || !in_array($redirect, $client['redirect_uris'], true)) {
            return $redirectResult->setPath('*/*/'); // invalid — do not bounce to an unverified URI
        }

        if (!$this->getRequest()->getParam('approve')) {
            return $redirectResult->setUrl($this->appendParams($redirect, ['error' => 'access_denied', 'state' => $state]));
        }

        $code = $this->storage->createAuthCode([
            'client_id'             => (string)$p['client_id'],
            'admin_id'              => (int)$this->_auth->getUser()->getId(),
            'redirect_uri'          => $redirect,
            'scope'                 => $p['scope'] ?? null,
            'code_challenge'        => $p['code_challenge'] ?? null,
            'code_challenge_method' => $p['code_challenge_method'] ?? null,
            'resource'              => $p['resource'] ?? null,
        ]);

        return $redirectResult->setUrl($this->appendParams($redirect, ['code' => $code, 'state' => $state]));
    }

    /**
     * @param array<string,string> $params
     */
    private function appendParams(string $url, array $params): string
    {
        $params = array_filter($params, static fn($v) => $v !== '' && $v !== null);

        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($params);
    }
}
