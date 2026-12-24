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
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Connect\ConnectionCheck;
use Scandiweb\Mcp\Model\OAuth\Urls;

/**
 * Buttons of the Connect AI page: the connection check, and "Switch on" for a connector an admin switched off on purpose (so it is never re-enabled just by opening the page).
 */
class Post extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Scandiweb_Mcp::use';

    public function __construct(
        Context $context,
        private readonly WriterInterface $writer,
        private readonly ReinitableConfigInterface $reinitableConfig,
        private readonly TypeListInterface $cacheTypes,
        private readonly ConnectionCheck $check,
        private readonly Config $config,
        private readonly Urls $urls
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $do = (string)$this->getRequest()->getParam('do');
        try {
            if ($do === 'check') {
                $this->check();
            } elseif ($do === 'enable') {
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
            } elseif ($do === 'images') {
                $this->require('Scandiweb_Mcp::connector_settings');
                $hosts = self::hosts((string)$this->getRequest()->getParam('hosts'));
                $this->writer->save('scandiweb_mcp/approval/image_hosts', implode("\n", $hosts));
                $this->cacheTypes->cleanType('config');
                $this->reinitableConfig->reinit();
                $this->messageManager->addSuccessMessage(__('The AI may now add images from: %1. Every image is still a proposal that waits for approval.', implode(', ', $hosts)));
            }
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index');
    }

    /**
     * @return string[] lower-case host names
     * @throws LocalizedException when one is not a plain host name
     */
    public static function hosts(string $input): array
    {
        $hosts = [];
        foreach (preg_split('/[\s,]+/', strtolower(trim($input))) ?: [] as $host) {
            $host = rtrim(preg_replace('#^https?://#', '', $host) ?? '', '/.');
            if ($host === '') {
                continue;
            }
            if (!preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host)) {
                throw new LocalizedException(__('"%1" is not a host name such as cdn.example.com.', $host));
            }
            $hosts[$host] = $host;
        }
        if (!$hosts) {
            throw new LocalizedException(__('Give at least one host name, such as cdn.example.com.'));
        }
        return array_values($hosts);
    }

    private function check(): void
    {
        if (!$this->config->isServerEnabled()) {
            throw new LocalizedException(__('The connector is switched off. Switch it on first, then check the connection.'));
        }
        foreach (ConnectionCheck::messages($this->check->run(), $this->urls->getIssuer()) as $message) {
            $message['ok'] ? $this->messageManager->addSuccessMessage($message['text']) : $this->messageManager->addErrorMessage($message['text']);
        }
    }

    private function require(string $resource): void
    {
        if (!$this->_authorization->isAllowed($resource)) {
            throw new LocalizedException(__('Your admin role is not allowed to do this.'));
        }
    }
}
