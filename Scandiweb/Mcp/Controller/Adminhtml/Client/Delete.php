<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\Adminhtml\Client;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Scandiweb\Mcp\Service\AccessTokenStorage;
use Scandiweb\Mcp\Service\OAuthStorage;
use Scandiweb\Mcp\Service\RequestLogger;

/**
 * Deletes a registered OAuth client, its pending authorization codes, and
 * revokes every access token issued to it.
 */
class Delete extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Scandiweb_Mcp::oauth_manage';

    public function __construct(
        Context $context,
        private OAuthStorage $storage,
        private AccessTokenStorage $accessTokens,
        private RequestLogger $requestLogger
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $id       = (int)$this->getRequest()->getParam('id');
        $clientId = $id > 0 ? $this->storage->getClientIdByEntityId($id) : null;

        if ($clientId === null) {
            $this->messageManager->addErrorMessage(__('This client no longer exists.'));

            return $this->resultRedirectFactory->create()->setPath('*/*/');
        }

        $revoked = $this->accessTokens->revokeByClient($clientId);
        $this->storage->deleteClient($clientId);

        $this->requestLogger->logOAuth('client_deleted', [
            'client_id'      => $clientId,
            'tokens_revoked' => $revoked,
            'by_admin'       => (int)$this->_auth->getUser()->getId(),
        ]);
        $this->messageManager->addSuccessMessage(
            __('The client was deleted and %1 access token(s) were revoked.', $revoked)
        );

        return $this->resultRedirectFactory->create()->setPath('*/*/');
    }
}
