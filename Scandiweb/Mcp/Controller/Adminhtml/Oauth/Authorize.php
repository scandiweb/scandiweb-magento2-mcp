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
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Service\AuthorizationRequestValidator;
use Scandiweb\Mcp\Service\EndpointGuard;
use Scandiweb\Mcp\Service\PendingAuthorization;
use Scandiweb\Mcp\Service\RedirectUriValidator;

/**
 * Admin OAuth consent screen. Reached (via redirect from the public authorize
 * endpoint) only after Magento admin login, so the authorizing identity is a real
 * admin user. Renders an Approve/Deny form that posts to AuthorizePost.
 *
 * Anyone can register a client and pick its name, so the screen leads with the
 * one thing the requester cannot fake — the host the authorization is sent to —
 * and labels the name as unverified.
 */
class Authorize extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Scandiweb_Mcp::mcp';

    public function __construct(
        Context $context,
        private RawFactory $rawFactory,
        private FormKey $formKey,
        private Config $config,
        private EndpointGuard $guard,
        private AuthorizationRequestValidator $requestValidator,
        private RedirectUriValidator $redirectUriValidator,
        private PendingAuthorization $pendingAuthorization
    ) {
        parent::__construct($context);
    }

    /**
     * An admin who is not logged in gets Magento's login form at this URL, and with
     * secret keys on (the default) the login ends on the dashboard, not here. Keep
     * the request so {@see \Scandiweb\Mcp\Observer\ResumeAuthorization} can
     * bring them back; execute() is not reached on this request.
     */
    public function dispatch(RequestInterface $request)
    {
        if (!$this->_auth->isLoggedIn() && $request instanceof Http && $request->isGet()
            && $this->guard->check() === null
        ) {
            $validated = $this->requestValidator->validate($request->getParams());
            if ($validated['error'] === null) {
                $this->pendingAuthorization->remember(
                    array_filter($validated['params'], static fn($value) => $value !== '')
                );
            }
        }

        return parent::dispatch($request);
    }

    /**
     * Skip admin secret-key validation: the public authorize endpoint that
     * redirects here cannot generate a valid key (different session). This action
     * only renders a form; the decision is a POST protected by the form key.
     */
    public function _processUrlKeys(): bool
    {
        return true;
    }

    public function execute(): ResultInterface
    {
        // The admin is here: nothing left to resume.
        $this->pendingAuthorization->forget();

        $status = $this->guard->check();
        if ($status !== null) {
            return $this->rawFactory->create()->setHttpResponseCode($status)->setContents(
                $status === EndpointGuard::STATUS_DISABLED ? 'Not found.' : 'Access denied.'
            );
        }

        $request = $this->requestValidator->validate($this->getRequest()->getParams());
        if ($request['error'] !== null) {
            return $this->message($request['error']);
        }

        $result = $this->rawFactory->create();
        $result->setHeader('Cache-Control', 'no-store', true);

        return $result->setContents($this->renderConsent((array)$request['client'], $request['params']));
    }

    /**
     * @param array<string,mixed> $client
     * @param array<string,string> $params
     */
    private function renderConsent(array $client, array $params): string
    {
        $postUrl   = $this->getUrl('scandiweb_mcp/oauth/authorizePost');
        $adminName = $this->escape((string)$this->_auth->getUser()->getUserName());
        $host      = $this->redirectUriValidator->getHost($params['redirect_uri']);
        $loopback  = $this->redirectUriValidator->isLoopback($params['redirect_uri']);
        $name      = trim((string)($client['client_name'] ?? ''));

        $destination = $loopback
            ? '<b>' . $this->escape($host) . '</b> &mdash; an application running on this computer'
            : '<b>' . $this->escape($host) . '</b>';
        $nameRow = $name !== ''
            ? '<span class="unverified">' . $this->escape($name) . '</span>'
            : '<span class="unverified">(none given)</span>';

        $hidden = '<input type="hidden" name="form_key" value="' . $this->escape($this->formKey->getFormKey()) . '">';
        foreach (AuthorizationRequestValidator::PARAMS as $key) {
            $hidden .= '<input type="hidden" name="' . $key . '" value="' . $this->escape($params[$key]) . '">';
        }

        return '<!doctype html><html><head><meta charset="utf-8"><title>Authorize MCP Access</title>'
            . '<style>body{font-family:sans-serif;max-width:560px;margin:60px auto;padding:0 20px;color:#303030}'
            . '.card{border:1px solid #e3e3e3;border-radius:8px;padding:28px}h1{font-size:20px;margin-top:0}'
            . 'dl{margin:18px 0}dt{font-size:12px;color:#666;margin-top:14px}dd{margin:4px 0 0;font-size:15px;word-break:break-all}'
            . '.dest{font-size:20px}.unverified{color:#555}'
            . '.box{border-radius:6px;padding:12px;margin:16px 0;font-size:13px;line-height:1.5}'
            . '.scope{background:#f5f5f5;color:#444}.warn{background:#fff4e5;color:#6b4400}'
            . 'button{font-size:15px;padding:10px 22px;border-radius:6px;border:0;cursor:pointer;margin-right:10px}'
            . '.approve{background:#eb5202;color:#fff}.deny{background:#e3e3e3}</style></head><body>'
            . '<div class="card"><h1>Authorize MCP access</h1>'
            . '<p>An application is asking to connect to this Magento store through MCP and act as admin user '
            . '<b>' . $adminName . '</b>.</p>'
            . '<dl>'
            . '<dt>Access will be sent to</dt><dd class="dest">' . $destination . '</dd>'
            . '<dt>Application name &mdash; not verified, chosen by the application itself</dt><dd>' . $nameRow . '</dd>'
            . '</dl>'
            . '<div class="box scope">If you authorize, the application can use every MCP tool your admin role permits: '
            . 'reading and changing store data such as CMS pages and blocks, categories, products and menus. '
            . 'Its access works on this store&rsquo;s MCP endpoint only, expires after '
            . $this->escape($this->formatLifetime($this->config->getAccessTokenLifetime()))
            . ', and can be revoked at any time under System &rarr; MCP Server &rarr; Access Tokens.</div>'
            . '<div class="box warn">Authorize only if you started this connection yourself, just now, and the address '
            . 'above is the service you are connecting. If you arrived here from a link somebody sent you, choose Deny.</div>'
            . '<form method="post" action="' . $this->escape($postUrl) . '">' . $hidden
            . '<button class="deny" type="submit" name="deny" value="1">Deny</button>'
            . '<button class="approve" type="submit" name="approve" value="1">Authorize</button>'
            . '</form></div></body></html>';
    }

    private function formatLifetime(int $seconds): string
    {
        if ($seconds % 3600 === 0) {
            $hours = intdiv($seconds, 3600);

            return $hours . ($hours === 1 ? ' hour' : ' hours');
        }
        $minutes = max(1, intdiv($seconds, 60));

        return $minutes . ($minutes === 1 ? ' minute' : ' minutes');
    }

    private function message(string $message): ResultInterface
    {
        return $this->rawFactory->create()->setHttpResponseCode(400)->setContents(
            '<p style="font-family:sans-serif;margin:40px">' . $this->escape($message) . '</p>'
        );
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
