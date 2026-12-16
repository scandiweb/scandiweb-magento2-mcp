<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\Adminhtml\Connect;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth\Session as AuthSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Connect\Presets;
use Scandiweb\Mcp\Model\OAuth\ClientBook;

/**
 * One-click steps from the Connect AI page. Each step checks its own permission, not only the page's.
 */
class Post extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Scandiweb_Mcp::use';

    public function __construct(
        Context $context,
        private readonly ClientBook $clients,
        private readonly Config $config,
        private readonly WriterInterface $writer,
        private readonly ReinitableConfigInterface $reinitableConfig,
        private readonly TypeListInterface $cacheTypes,
        private readonly AuthSession $authSession
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $do = (string)$this->getRequest()->getParam('do');
        try {
            if ($do === 'enable') {
                $this->require('Scandiweb_Mcp::connector_settings');
                $this->writer->save('scandiweb_mcp/endpoint/active', '1');
                $this->cacheTypes->cleanType('config');
                $this->reinitableConfig->reinit();
                $this->messageManager->addSuccessMessage(__('The connector is on.'));
            } elseif ($preset = Presets::get($do)) {
                $this->require('Scandiweb_Mcp::clients');
                if ($this->clients->get($do) === null) {
                    $scopes = $this->config->isWritingAllowed() ? ['mcp:read', 'mcp:write'] : ['mcp:read'];
                    $this->clients->create($preset['name'], $preset['redirect_uris'], $scopes, $this->adminId(), $do);
                    $this->messageManager->addSuccessMessage(__('Client "%1" is ready.', $do));
                } else {
                    $this->messageManager->addNoticeMessage(__('Client "%1" already exists; nothing changed.', $do));
                }
            }
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index');
    }

    private function require(string $resource): void
    {
        if (!$this->_authorization->isAllowed($resource)) {
            throw new LocalizedException(__('Your admin role is not allowed to do this.'));
        }
    }

    private function adminId(): ?int
    {
        $id = $this->authSession->getUser()?->getId();
        return $id === null ? null : (int)$id;
    }
}
