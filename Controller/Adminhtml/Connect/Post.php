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
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;

/**
 * "Switch on" from the Connect AI page, for a connector an admin switched off on purpose (so it is never re-enabled just by opening the page).
 */
class Post extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Scandiweb_Mcp::use';

    public function __construct(
        Context $context,
        private readonly WriterInterface $writer,
        private readonly ReinitableConfigInterface $reinitableConfig,
        private readonly TypeListInterface $cacheTypes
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
            } elseif ($do === 'bridge') {
                $this->require('Scandiweb_Mcp::connector_settings');
                $this->writer->save('scandiweb_mcp/api_bridge/enabled', '1');
                $this->writer->save('scandiweb_mcp/api_bridge/allowed_routes', '* *');
                $this->cacheTypes->cleanType('config');
                $this->reinitableConfig->reinit();
                $this->messageManager->addSuccessMessage(__('The REST bridge is on for every route your role allows; changes through it are proposals that wait for approval.'));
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

}
