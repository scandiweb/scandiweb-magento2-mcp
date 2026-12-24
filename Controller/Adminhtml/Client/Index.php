<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\Adminhtml\Client;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth\Session as AuthSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Escaper;
use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Controller\Adminhtml\RawPageTrait;
use Scandiweb\Mcp\Model\OAuth\ClientBook;
use Scandiweb\Mcp\Model\OAuth\Urls;
use Scandiweb\Mcp\Model\Token\TokenAdmin;

class Index extends Action implements HttpGetActionInterface, HttpPostActionInterface
{
    use RawPageTrait;

    public const ADMIN_RESOURCE = 'Scandiweb_Mcp::clients';

    public function __construct(
        Context $context,
        private readonly ClientBook $clients,
        private readonly TokenAdmin $tokens,
        private readonly Urls $urls,
        private readonly AuthSession $authSession,
        protected readonly RawFactory $rawFactory,
        private readonly FormKey $formKey,
        protected readonly Escaper $escaper
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        if ($this->getRequest()->isPost()) {
            $this->handlePost();
            return $this->resultRedirectFactory->create()->setPath('*/*/index');
        }
        return $this->page('AI clients and tokens', $this->messages() . $this->clientsHtml() . $this->tokensHtml() . $this->createHtml());
    }

    private function handlePost(): void
    {
        $post = $this->getRequest()->getPostValue();
        try {
            switch ((string)($post['do'] ?? '')) {
                case 'create':
                    $scopes = array_values(array_filter([(string)($post['scope_read'] ?? ''), (string)($post['scope_write'] ?? '')]));
                    $id = $this->clients->create(
                        (string)($post['name'] ?? ''),
                        preg_split('/\s+/', trim((string)($post['redirect_uris'] ?? ''))) ?: [],
                        $scopes,
                        (int)$this->authSession->getUser()->getId(),
                        trim((string)($post['client_id'] ?? '')) ?: null
                    );
                    if (!empty($post['confidential'])) {
                        $secret = $this->clients->issueSecret($id);
                        $this->messageManager->addSuccessMessage(__('Client created. client_id: %1  client_secret (shown once, copy it now): %2', $id, $secret));
                    } else {
                        $this->messageManager->addSuccessMessage(__('Client created. client_id: %1', $id));
                    }
                    break;
                case 'new_secret':
                    $secret = $this->clients->issueSecret((string)$post['client_id']);
                    $this->messageManager->addSuccessMessage(__('New client_secret for %1 (shown once; the old one stopped working): %2', (string)$post['client_id'], $secret));
                    break;
                case 'scopes':
                    $scopes = array_values(array_filter([(string)($post['scope_read'] ?? ''), (string)($post['scope_write'] ?? '')]));
                    $this->clients->setScopes((string)$post['client_id'], $scopes);
                    $this->messageManager->addSuccessMessage(__('Scopes saved. Removed scopes stop working for existing connections at their next token refresh (within the access token lifetime); added scopes apply after the user connects again.'));
                    break;
                case 'revoke_client':
                    $this->clients->revoke((string)$post['client_id']);
                    $this->messageManager->addSuccessMessage(__('Client revoked; all its tokens stopped working.'));
                    break;
                case 'revoke_token':
                    $this->tokens->revokeFamily((int)$post['token_id']);
                    $this->messageManager->addSuccessMessage(__('Connection revoked.'));
                    break;
                default:
                    throw new LocalizedException(__('Unknown action.'));
            }
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        }
    }

    private function form(string $inner, string $confirm = ''): string
    {
        return '<form method="post" style="display:inline" action="' . $this->e($this->getUrl('*/*/index')) . '"'
            . ($confirm !== '' ? ' onsubmit="return confirm(\'' . $this->e($confirm) . '\')"' : '') . '>'
            . '<input type="hidden" name="form_key" value="' . $this->e($this->formKey->getFormKey()) . '">' . $inner . '</form>';
    }

    private function clientsHtml(): string
    {
        $rows = '';
        foreach ($this->clients->allClients() as $c) {
            $id = $this->e($c['client_id']);
            $scopes = $c['allowed_scopes'];
            $rows .= '<tr><td><b>' . $this->e($c['name']) . '</b><br><small>' . $id . ($c['confidential'] ? ' · has a secret' : '') . '</small></td>'
                . '<td><small>' . $this->e(implode("\n", $c['redirect_uris'])) . '</small></td>'
                . '<td>' . ($c['revoked'] ? '<span class="st rejected">revoked</span>' : $this->form(
                    '<input type="hidden" name="do" value="scopes"><input type="hidden" name="client_id" value="' . $id . '">'
                    . '<label><input type="checkbox" name="scope_read" value="mcp:read"' . (in_array('mcp:read', $scopes, true) ? ' checked' : '') . '> read</label> '
                    . '<label><input type="checkbox" name="scope_write" value="mcp:write"' . (in_array('mcp:write', $scopes, true) ? ' checked' : '') . '> write</label> '
                    . '<button type="submit">Save</button>'
                )) . '</td>'
                . '<td>' . ($c['revoked'] ? '' : $this->form(
                    '<input type="hidden" name="do" value="revoke_client"><input type="hidden" name="client_id" value="' . $id . '"><button type="submit">Revoke</button>',
                    'Revoke this client? All its connections stop immediately.'
                ) . ' ' . $this->form(
                    '<input type="hidden" name="do" value="new_secret"><input type="hidden" name="client_id" value="' . $id . '"><button type="submit">' . ($c['confidential'] ? 'New secret' : 'Add secret') . '</button>',
                    $c['confidential'] ? 'Issue a new secret? The current one stops working at once.' : 'Give this client a secret? From then on it must send the secret with every token request.'
                )) . '</td></tr>';
        }
        return '<h1>AI clients and tokens</h1><p>MCP address for AI clients: <b>' . $this->e($this->urls->getResource()) . '</b></p>'
            . '<h2>Clients</h2>' . ($rows === '' ? '<p>No clients yet.</p>' : '<table><tr><th>Client</th><th>Redirect URIs</th><th>May request</th><th></th></tr>' . $rows . '</table>');
    }

    private function tokensHtml(): string
    {
        $rows = '';
        foreach ($this->tokens->getActive() as $t) {
            $rows .= '<tr><td>' . $this->e($t['username'] ?? ('#' . $t['admin_user_id'])) . '</td><td>' . $this->e($t['client_id']) . '</td><td>' . $this->e($t['scope']) . '</td>'
                . '<td>' . $this->e($t['created_at']) . '</td><td>' . ($t['last_used_at'] ? $this->e(gmdate('Y-m-d H:i:s', (int)$t['last_used_at'])) : '—') . '</td>'
                . '<td>' . $this->e(gmdate('Y-m-d', (int)$t['refresh_expires_at'])) . '</td>'
                . '<td>' . $this->form('<input type="hidden" name="do" value="revoke_token"><input type="hidden" name="token_id" value="' . (int)$t['entity_id'] . '"><button type="submit">Revoke</button>', 'Disconnect this AI connection?') . '</td></tr>';
        }
        return '<h2>Active connections</h2>' . ($rows === '' ? '<p>None.</p>'
            : '<table><tr><th>Admin</th><th>Client</th><th>Scope</th><th>Connected</th><th>Last used (UTC)</th><th>Valid until</th><th></th></tr>' . $rows . '</table>');
    }

    private function createHtml(): string
    {
        return '<h2>Add a client</h2>' . $this->form(
            '<input type="hidden" name="do" value="create"><table>'
            . '<tr><th>Name</th><td><input name="name" required style="width:60%" placeholder="Claude"></td></tr>'
            . '<tr><th>Redirect URIs</th><td><textarea name="redirect_uris" rows="3" style="width:60%" placeholder="https://claude.ai/api/mcp/auth_callback"></textarea><br><small>Exact URLs, one per line. https only (http only for localhost).</small></td></tr>'
            . '<tr><th>Client ID</th><td><input name="client_id" maxlength="64" style="width:40%" placeholder="(random)"></td></tr>'
            . '<tr><th>May request</th><td><label><input type="checkbox" name="scope_read" value="mcp:read" checked> read</label> <label><input type="checkbox" name="scope_write" value="mcp:write"> write (changes still need approval)</label></td></tr>'
            . '<tr><th>Client secret</th><td><label><input type="checkbox" name="confidential" value="1"> issue a client secret</label><br><small>For apps that run on a server and ask for a client ID and secret, such as Microsoft Copilot Studio (Manual). Shown once.</small></td></tr>'
            . '</table><p><button type="submit">Create client</button></p>'
        );
    }

    private function messages(): string
    {
        $out = '';
        foreach ($this->messageManager->getMessages(true)->getItems() as $m) {
            $out .= '<p style="padding:8px;background:' . ($m->getType() === 'error' ? '#f8d7da' : '#d4edda') . '">' . $this->e($m->getText()) . '</p>';
        }
        return $out;
    }
}
