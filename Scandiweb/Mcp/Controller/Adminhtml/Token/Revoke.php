<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\Adminhtml\Token;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Scandiweb\Mcp\Service\AccessTokenStorage;
use Scandiweb\Mcp\Service\RequestLogger;

/**
 * Revokes one MCP access token. Works whether or not the MCP server is enabled.
 */
class Revoke extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Scandiweb_Mcp::oauth_manage';

    public function __construct(
        Context $context,
        private AccessTokenStorage $accessTokens,
        private RequestLogger $requestLogger
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $id = (int)$this->getRequest()->getParam('id');

        if ($id > 0 && $this->accessTokens->revoke($id)) {
            $this->requestLogger->logOAuth('token_revoked', [
                'token_id' => $id,
                'by_admin' => (int)$this->_auth->getUser()->getId(),
            ]);
            $this->messageManager->addSuccessMessage(__('The access token was revoked.'));
        } else {
            $this->messageManager->addErrorMessage(__('This token does not exist or was already revoked.'));
        }

        return $this->resultRedirectFactory->create()->setPath('*/*/');
    }
}
