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
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Scandiweb\Mcp\Service\AuthorizationRequestValidator;
use Scandiweb\Mcp\Service\EndpointGuard;
use Scandiweb\Mcp\Service\OAuthStorage;
use Scandiweb\Mcp\Service\RequestLogger;

/**
 * Handles the admin's Approve/Deny decision: on approve, issues a one-time
 * authorization code and sends the browser back to the client's redirect_uri. The
 * request is validated again with the same rules as the consent screen, and the
 * POST is protected by the admin form key.
 *
 * The browser is sent on by a page that navigates, not by a 302: Magento's admin
 * Content Security Policy has "form-action 'self'", and in restrict mode Chromium
 * applies that to a redirect answering a form post, so a 302 to the client would
 * be blocked and Authorize would appear to do nothing.
 */
class AuthorizePost extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Scandiweb_Mcp::mcp';

    public function __construct(
        Context $context,
        private RawFactory $rawFactory,
        private OAuthStorage $storage,
        private EndpointGuard $guard,
        private AuthorizationRequestValidator $requestValidator,
        private RequestLogger $requestLogger
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $status = $this->guard->check();
        if ($status !== null) {
            return $this->rawFactory->create()->setHttpResponseCode($status)->setContents(
                $status === EndpointGuard::STATUS_DISABLED ? 'Not found.' : 'Access denied.'
            );
        }

        $request = $this->requestValidator->validate($this->getRequest()->getParams());
        if ($request['error'] !== null) {
            // Invalid: answer here, never bounce to a redirect_uri that did not validate.
            return $this->rawFactory->create()->setHttpResponseCode(400)->setContents(
                '<p style="font-family:sans-serif;margin:40px">'
                . htmlspecialchars($request['error'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
            );
        }

        $params     = $request['params'];
        // The stored id, not the submitted one: MySQL matches it case-insensitively.
        $clientId   = (string)$request['client']['client_id'];
        $adminId    = (int)$this->_auth->getUser()->getId();
        $logContext = [
            'admin_id'  => $adminId,
            'client_id' => $clientId,
            'redirect'  => $params['redirect_uri'],
            'ip'        => $this->guard->getClientIp(),
        ];

        if (!$this->getRequest()->getParam('approve')) {
            $this->requestLogger->logOAuth('consent_denied', $logContext);

            return $this->sendTo($this->appendParams(
                $params['redirect_uri'],
                ['error' => 'access_denied', 'state' => $params['state']]
            ));
        }

        $code = $this->storage->createAuthCode([
            'client_id'             => $clientId,
            'admin_id'              => $adminId,
            'redirect_uri'          => $params['redirect_uri'],
            'scope'                 => $params['scope'] !== '' ? $params['scope'] : null,
            'code_challenge'        => $params['code_challenge'],
            'code_challenge_method' => $params['code_challenge_method'],
            'resource'              => $params['resource'] !== '' ? $params['resource'] : null,
        ]);
        $this->storage->markClientAuthorized($clientId);
        $this->requestLogger->logOAuth('consent_approved', $logContext);

        return $this->sendTo($this->appendParams(
            $params['redirect_uri'],
            ['code' => $code, 'state' => $params['state']]
        ));
    }

    /**
     * A page that takes the browser to $url, which is always a validated
     * redirect_uri plus url-encoded parameters.
     */
    private function sendTo(string $url): ResultInterface
    {
        $href   = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $result = $this->rawFactory->create();
        $result->setHeader('Cache-Control', 'no-store', true);
        $result->setHeader('Referrer-Policy', 'no-referrer', true);

        return $result->setContents(
            '<!doctype html><html><head><meta charset="utf-8"><meta name="referrer" content="no-referrer">'
            . '<meta http-equiv="refresh" content="0;url=' . $href . '"><title>Returning to the application</title></head>'
            . '<body><p style="font-family:sans-serif;margin:40px">Returning to the application&hellip; '
            . '<a href="' . $href . '">Continue</a> if nothing happens.</p></body></html>'
        );
    }

    /**
     * @param array<string,string> $params
     */
    private function appendParams(string $url, array $params): string
    {
        $params = array_filter($params, static fn($v) => $v !== '' && $v !== null);

        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($params);
    }
}
