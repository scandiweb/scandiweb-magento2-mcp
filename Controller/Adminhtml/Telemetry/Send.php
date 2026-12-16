<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\Adminhtml\Telemetry;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Scandiweb\Mcp\Model\Telemetry\Sender;

class Send extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Scandiweb_Mcp::connector_settings';

    public function __construct(Context $context, private readonly Sender $sender)
    {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $result = $this->sender->send();
        if ($result['sent']) {
            $this->messageManager->addSuccessMessage(__(
                'Report sent to scandiweb (HTTP %1, %2 tool calls since the last report).%3',
                $result['status'],
                $result['calls'] ?? 0,
                !empty($result['registered']) ? ' ' . __('This store registered itself and got its key.') : ''
            ));
        } else {
            $this->messageManager->addErrorMessage(__(
                'Report not sent: %1.',
                isset($result['status']) ? 'HTTP ' . $result['status'] . (isset($result['error']) ? ', ' . $result['error'] : '')
                    : ($result['error'] ?? 'unknown error')
            ));
        }
        return $this->resultRedirectFactory->create()->setPath('adminhtml/system_config/edit', ['section' => 'scandiweb_mcp']);
    }
}
