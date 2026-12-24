<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\OAuth;

use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Escaper;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\OAuth\AuthorizeRequestValidator;
use Scandiweb\Mcp\Model\OAuth\OAuthRejection;
use Scandiweb\Mcp\Model\OAuth\PendingAuthorization;
use Scandiweb\Mcp\Model\OAuth\Urls;

/**
 * Public entry point: validates the request, parks it, and sends the browser to the admin consent screen.
 */
class Authorize implements HttpGetActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly AuthorizeRequestValidator $validator,
        private readonly PendingAuthorization $pending,
        private readonly BackendUrl $backendUrl,
        private readonly RedirectFactory $redirectFactory,
        private readonly RawFactory $rawFactory,
        private readonly Escaper $escaper,
        private readonly Config $config,
        private readonly Urls $urls
    ) {
    }

    public function execute(): ResultInterface
    {
        if (!$this->config->isServerEnabled()) {
            return $this->errorPage('The AI connector is disabled on this store.', 404);
        }
        try {
            $validated = $this->validator->validate($this->request->getParams());
        } catch (OAuthRejection $e) {
            if (!$e->isRedirectable()) {
                return $this->errorPage($e->getMessage(), $e->getHttpStatus());
            }
            return $this->redirectFactory->create()->setUrl($this->errorRedirect($e));
        }

        // The id travels in the URL: the admin may live on another domain, so a frontend cookie would not reach it.
        $id = $this->pending->save($validated);
        return $this->redirectFactory->create()->setUrl(
            $this->backendUrl->getUrl('scandiweb_mcp/oauth/authorize', ['_nosecret' => true, '_query' => ['request' => $id]])
        );
    }

    private function errorRedirect(OAuthRejection $e): string
    {
        $params = $this->request->getParams();
        $query = http_build_query(array_filter([
            'error' => $e->getError(),
            'error_description' => $e->getMessage(),
            'state' => is_string($params['state'] ?? null) ? $params['state'] : null,
            'iss' => $this->urls->getIssuer(),
        ]));
        $uri = (string)$params['redirect_uri'];
        return $uri . (str_contains($uri, '?') ? '&' : '?') . $query;
    }

    private function errorPage(string $message, int $status): Raw
    {
        return $this->rawFactory->create()
            ->setHttpResponseCode($status)
            ->setHeader('Content-Type', 'text/html; charset=utf-8', true)
            ->setContents('<!doctype html><meta charset="utf-8"><title>Authorization error</title>'
                . '<body style="font-family:sans-serif;max-width:640px;margin:4em auto">'
                . '<h1>Authorization error</h1><p>' . $this->escaper->escapeHtml($message) . '</p></body>');
    }
}
