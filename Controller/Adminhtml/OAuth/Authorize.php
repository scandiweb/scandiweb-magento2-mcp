<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\Adminhtml\OAuth;

use Magento\Backend\App\Action\Context;
use Magento\Backend\App\Action;
use Magento\Backend\Model\Auth\Session as AuthSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Escaper;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\OAuth\AuthCodeService;
use Scandiweb\Mcp\Model\OAuth\PendingAuthorization;
use Scandiweb\Mcp\Model\OAuth\PendingConsentCookie;
use Scandiweb\Mcp\Model\OAuth\Urls;

/**
 * Consent screen. GET skips the URL secret key (the link comes from outside the admin);
 * the POST that grants access is still protected by the admin form key.
 */
class Authorize extends Action implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Scandiweb_Mcp::use';

    protected $_publicActions = ['authorize'];

    public function __construct(
        Context $context,
        private readonly PendingAuthorization $pending,
        private readonly AuthCodeService $authCodes,
        private readonly PendingConsentCookie $pendingConsent,
        private readonly AuthSession $authSession,
        private readonly RawFactory $rawFactory,
        private readonly FormKey $formKey,
        private readonly Escaper $escaper,
        private readonly Urls $urls,
        private readonly AdminScope $adminScope
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $id = (string)($this->getRequest()->getParam('request') ?: $this->pendingConsent->pendingId());
        $this->pendingConsent->forget();
        $request = $this->pending->load($id);
        if ($request === null) {
            return $this->page('<h1>Nothing to authorize</h1><p>This authorization request has expired or was already used. Start the connection again from your AI client.</p>');
        }
        if ($this->adminScope->forAdmin((int)$this->authSession->getUser()->getId())->isDenied()) {
            return $this->page('<h1>Cannot connect</h1><p>' . $this->escaper->escapeHtml(AdminScope::DENIED_MESSAGE) . '</p>');
        }
        if (!$this->getRequest()->isPost()) {
            return $this->page($this->consentHtml($request, $id));
        }

        $this->pending->delete($id);

        $params = ['state' => $request['state'] ?: null, 'iss' => $this->urls->getIssuer()];
        $decision = (string)$this->getRequest()->getPost('decision');
        if ($decision === 'approve' || $decision === 'approve_read') {
            $params['code'] = $this->authCodes->create(
                $request['client_id'],
                (int)$this->authSession->getUser()->getId(),
                $request['redirect_uri'],
                $decision === 'approve_read' ? 'mcp:read' : $request['scope'],
                $request['code_challenge']
            );
        } else {
            $params['error'] = 'access_denied';
        }
        $uri = $request['redirect_uri'];
        return $this->resultRedirectFactory->create()
            ->setUrl($uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query(array_filter($params)));
    }

    private function consentHtml(array $request, string $id): string
    {
        $user = $this->authSession->getUser();
        $role = $user->getRole() ? (string)$user->getRole()->getRoleName() : '';
        $host = (string)parse_url($request['redirect_uri'], PHP_URL_HOST);
        // Look-alike letters (Cyrillic "с" in "сlaude.ai") show as the real name; the punycode form shows the difference.
        $ascii = function_exists('idn_to_ascii') ? (string)(idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $host) : $host;
        $lookAlike = $ascii !== $host || preg_match('/[^\x20-\x7e]/', $host);
        $selfRegistered = str_starts_with((string)$request['client_id'], 'smcp-dcr-');
        $wantsWrite = in_array('mcp:write', explode(' ', $request['scope']), true);
        $scopes = array_map(
            fn(string $s) => $s === 'mcp:write' ? 'read <b>and change</b> store data' : 'read store data',
            explode(' ', $request['scope'])
        );
        $e = fn($v) => $this->escaper->escapeHtml((string)$v);

        return '<p style="color:#666;margin:0">Scandiweb AI Connector for Magento</p><h1>Connect an AI assistant?</h1>'
            . '<p><b>' . $e($request['client_name']) . '</b> wants to ' . implode(', ', $scopes) . ' as you.</p>'
            . '<table style="border-collapse:collapse">'
            . '<tr><td style="padding:4px 12px 4px 0;color:#666">Access is sent to</td><td><b>' . $e($ascii) . '</b>'
            . ($lookAlike ? ' <span style="color:#a00;font-weight:bold">(written with non-Latin letters as "' . $e($host) . '": this is NOT the site it looks like)</span>' : '') . '</td></tr>'
            . '<tr><td style="padding:4px 12px 4px 0;color:#666">Acting as</td><td>' . $e($user->getUserName()) . ($role !== '' ? ' (role: ' . $e($role) . ')' : '') . '</td></tr>'
            . '</table>'
            . '<p style="color:#666">The assistant can only do what your admin role allows. Every action is logged. You can revoke access at any time.</p>'
            . '<p style="color:#a00">Only continue if you started this connection yourself and recognise <b>' . $e($ascii) . '</b>.</p>'
            . ($selfRegistered ? '<p style="color:#a00">This app registered itself with your store a moment ago. If someone sent you this link, choose Deny.</p>' : '')
            . '<form method="post" action="?request=' . $e($id) . '">'
            . '<input type="hidden" name="form_key" value="' . $e($this->formKey->getFormKey()) . '">'
            . '<button name="decision" value="approve" type="submit" style="padding:8px 20px;margin-right:8px">Allow</button>'
            . ($wantsWrite ? '<button name="decision" value="approve_read" type="submit" style="padding:8px 20px;margin-right:8px">Allow read-only</button>' : '')
            . '<button name="decision" value="deny" type="submit" style="padding:8px 20px">Deny</button>'
            . '</form>';
    }

    private function page(string $body): Raw
    {
        return $this->rawFactory->create()
            ->setHeader('Content-Type', 'text/html; charset=utf-8', true)
            ->setHeader('X-Frame-Options', 'DENY', true)
            ->setHeader('Cache-Control', 'no-store', true)
            ->setContents('<!doctype html><meta charset="utf-8"><title>Connect AI assistant</title>'
                . '<body style="font-family:sans-serif;max-width:640px;margin:4em auto;line-height:1.5">' . $body . '</body>');
    }
}
