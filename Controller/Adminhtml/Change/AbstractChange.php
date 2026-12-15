<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\Adminhtml\Change;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth\Session as AuthSession;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Escaper;
use Scandiweb\Mcp\Model\Change\ChangeRepository;
use Scandiweb\Mcp\Model\Change\ChangeService;

abstract class AbstractChange extends Action
{
    public const ADMIN_RESOURCE = 'Scandiweb_Mcp::changes';

    public function __construct(
        Context $context,
        protected readonly ChangeRepository $repository,
        protected readonly ChangeService $changes,
        protected readonly AuthSession $authSession,
        protected readonly RawFactory $rawFactory,
        protected readonly FormKey $formKey,
        protected readonly Escaper $escaper
    ) {
        parent::__construct($context);
    }

    use \Scandiweb\Mcp\Controller\Adminhtml\RawPageTrait;
}
