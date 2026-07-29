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
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey;
use Scandiweb\Mcp\Service\OAuthStorage;

/**
 * Admin OAuth consent screen. Reached (via redirect from the public authorize
 * endpoint) only after Magento admin login, so the authorizing identity is a real
 * admin user. Renders an Approve/Deny form that posts to AuthorizePost.
 */
class Authorize extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Scandiweb_Mcp::mcp';

    public function __construct(
        Context $context,
        private RawFactory $rawFactory,
        private OAuthStorage $storage,
        private FormKey $formKey
    ) {
        parent::__construct($context);
    }

    /**
     * Skip admin secret-key validation: the public authorize endpoint that
     * redirects here cannot generate a valid key (different session). Security is
     * provided by admin authentication + PKCE + client/redirect validation.
     */
    public function _processUrlKeys(): bool
    {
        return true;
    }

    public function execute(): ResultInterface
    {
        $p        = $this->getRequest()->getParams();
        $clientId = (string)($p['client_id'] ?? '');
        $redirect = (string)($p['redirect_uri'] ?? '');

        $client = $clientId !== '' ? $this->storage->getClient($clientId) : null;
        if ($client === null) {
            return $this->raw('Invalid client_id.');
        }
        if (!in_array($redirect, $client['redirect_uris'], true)) {
            return $this->raw('redirect_uri is not registered for this client.');
        }
        if (($p['response_type'] ?? '') !== 'code') {
            return $this->raw('Unsupported response_type (expected "code").');
        }

        return $this->rawFactory->create()->setContents($this->renderConsent($client, $p));
    }

    /**
     * @param array<string,mixed> $client
     * @param array<string,mixed> $p
     */
    private function renderConsent(array $client, array $p): string
    {
        $postUrl  = $this->getUrl('scandiweb_mcp/oauth/authorizePost');
        $name     = htmlspecialchars((string)($client['client_name'] ?: $client['client_id']), ENT_QUOTES);
        $adminName = htmlspecialchars((string)$this->_auth->getUser()->getUserName(), ENT_QUOTES);
        $pass     = ['client_id', 'redirect_uri', 'state', 'scope', 'code_challenge', 'code_challenge_method', 'resource', 'response_type'];

        $hidden = '<input type="hidden" name="form_key" value="' . htmlspecialchars($this->formKey->getFormKey(), ENT_QUOTES) . '">';
        foreach ($pass as $k) {
            $hidden .= '<input type="hidden" name="' . $k . '" value="' . htmlspecialchars((string)($p[$k] ?? ''), ENT_QUOTES) . '">';
        }

        return '<!doctype html><html><head><meta charset="utf-8"><title>Authorize MCP Access</title>'
            . '<style>body{font-family:sans-serif;max-width:520px;margin:60px auto;padding:0 20px;color:#303030}'
            . '.card{border:1px solid #e3e3e3;border-radius:8px;padding:28px}h1{font-size:20px}'
            . '.app{font-weight:bold}.scope{background:#f5f5f5;border-radius:6px;padding:12px;margin:16px 0;font-size:13px;color:#555}'
            . 'button{font-size:15px;padding:10px 22px;border-radius:6px;border:0;cursor:pointer;margin-right:10px}'
            . '.approve{background:#eb5202;color:#fff}.deny{background:#e3e3e3}</style></head><body>'
            . '<div class="card"><h1>Authorize MCP access</h1>'
            . '<p><span class="app">' . $name . '</span> is requesting access to this Magento store via MCP, '
            . 'acting as admin user <b>' . $adminName . '</b>.</p>'
            . '<div class="scope">The connected AI will be able to use the MCP tools your admin role permits '
            . '(view and edit content such as CMS pages/blocks, categories and menus).</div>'
            . '<form method="post" action="' . htmlspecialchars($postUrl, ENT_QUOTES) . '">' . $hidden
            . '<button class="approve" type="submit" name="approve" value="1">Authorize</button>'
            . '<button class="deny" type="submit" name="deny" value="1">Deny</button>'
            . '</form></div></body></html>';
    }

    private function raw(string $message): ResultInterface
    {
        return $this->rawFactory->create()->setContents('<p style="font-family:sans-serif;margin:40px">' . htmlspecialchars($message, ENT_QUOTES) . '</p>');
    }
}
