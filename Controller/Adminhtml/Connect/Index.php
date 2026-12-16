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
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use Scandiweb\Mcp\Model\Connect\Setup;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Scandiweb_Mcp::use';

    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly Setup $setup,
        private readonly AuthSession $authSession
    ) {
        parent::__construct($context);
    }

    public function execute(): Page
    {
        // Opening the page is the whole setup: the ready-made clients appear without a click.
        if ($this->_authorization->isAllowed('Scandiweb_Mcp::clients')) {
            try {
                $id = $this->authSession->getUser()?->getId();
                $this->setup->ensurePresets($id === null ? null : (int)$id);
            } catch (LocalizedException) {
                // The page still works; the Claude Code card then shows how to ask an admin.
            }
        }
        $page = $this->pageFactory->create();
        $page->setActiveMenu('Scandiweb_Mcp::connect_menu');
        $page->getConfig()->getTitle()->prepend(__('Connect AI'));
        return $page;
    }
}
