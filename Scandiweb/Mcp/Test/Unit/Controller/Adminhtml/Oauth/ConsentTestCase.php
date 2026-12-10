<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Controller\Adminhtml\Oauth;

use Magento\Backend\App\Action\Context;
use Magento\Backend\Helper\Data as BackendHelper;
use Magento\Backend\Model\Auth;
use Magento\Framework\App\ActionFlag;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Validator\Locale;
use Magento\User\Model\User;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Service\AuthorizationRequestValidator;
use Scandiweb\Mcp\Service\EndpointGuard;
use Scandiweb\Mcp\Service\OAuthStorage;
use Scandiweb\Mcp\Service\PendingAuthorization;
use Scandiweb\Mcp\Service\Pkce;
use Scandiweb\Mcp\Service\RedirectUriValidator;
use Scandiweb\Mcp\Test\Unit\FakeBackendSession;

/**
 * Shared wiring for the consent screen and decision tests: a real request
 * validator over a stored client, and result doubles that record their output.
 */
abstract class ConsentTestCase extends TestCase
{
    protected const REDIRECT  = 'https://claude.ai/api/mcp/auth_callback';
    protected const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    /** @var OAuthStorage&MockObject */
    protected $storage;

    /** @var EndpointGuard&MockObject */
    protected $guard;

    /** @var Config&MockObject */
    protected $config;

    protected string $rawContents = '';

    protected int $rawCode = 200;

    /** Where the page returned by the decision sends the browser, if anywhere. */
    protected ?string $redirectedTo = null;

    protected bool $loggedIn = true;

    protected FakeBackendSession $session;

    /** @var array<string,mixed> */
    protected array $clientRow = ['client_id' => 'mcp-known', 'client_name' => 'Claude', 'redirect_uris' => [self::REDIRECT]];

    protected function setUp(): void
    {
        $this->storage = $this->createMock(OAuthStorage::class);
        // Like MySQL's default collation, the lookup ignores case.
        $this->storage->method('getClient')->willReturnCallback(
            fn(string $id) => strtolower($id) === 'mcp-known' ? $this->clientRow : null
        );

        $this->session = new FakeBackendSession();
        $this->session->values['locale'] = 'en_US';

        $this->guard = $this->createMock(EndpointGuard::class);
        $this->guard->method('getClientIp')->willReturn('203.0.113.7');

        $this->config = $this->createMock(Config::class);
        $this->config->method('getAllowedRedirectHosts')->willReturn(['claude.ai']);
        $this->config->method('isLoopbackRedirectAllowed')->willReturn(true);
        $this->config->method('getAccessTokenLifetime')->willReturn(14400);
    }

    protected function redirectUriValidator(): RedirectUriValidator
    {
        return new RedirectUriValidator($this->config);
    }

    protected function pendingAuthorization(): PendingAuthorization
    {
        return new PendingAuthorization($this->session);
    }

    protected function requestValidator(): AuthorizationRequestValidator
    {
        return new AuthorizationRequestValidator($this->storage, $this->redirectUriValidator(), new Pkce());
    }

    /**
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    protected function params(array $override = []): array
    {
        return array_merge([
            'client_id'             => 'mcp-known',
            'redirect_uri'          => self::REDIRECT,
            'response_type'         => 'code',
            'state'                 => 'st4te',
            'code_challenge'        => self::CHALLENGE,
            'code_challenge_method' => 'S256',
        ], $override);
    }

    /**
     * @param array<string,mixed> $params
     */
    protected function context(array $params, string $method = 'GET'): Context
    {
        $request = $this->createMock(Http::class);
        $request->method('getParams')->willReturn($params);
        $request->method('getParam')->willReturnCallback(static fn($name, $default = null) => $params[$name] ?? $default);
        $request->method('isGet')->willReturn($method === 'GET');
        // Not dispatched: what the admin login plugin leaves behind for a visitor who is not logged in.
        $request->method('isDispatched')->willReturn(false);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('7');
        $user->method('getUserName')->willReturn('content.editor');
        $auth = $this->createMock(Auth::class);
        $auth->method('getUser')->willReturn($user);
        $auth->method('isLoggedIn')->willReturnCallback(fn() => $this->loggedIn);

        $helper = $this->createMock(BackendHelper::class);
        $helper->method('getUrl')->willReturn('https://store.example/admin/mcp/oauth/authorizePost/');

        $actionFlag = $this->createMock(ActionFlag::class);
        $actionFlag->method('get')->willReturn(true);
        $localeValidator = $this->createMock(Locale::class);
        $localeValidator->method('isValid')->willReturn(false);
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturn($localeValidator);

        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResponse')->willReturn($this->createMock(HttpResponse::class));
        $context->method('getAuth')->willReturn($auth);
        $context->method('getHelper')->willReturn($helper);
        $context->method('getSession')->willReturn($this->session);
        $context->method('getActionFlag')->willReturn($actionFlag);
        $context->method('getObjectManager')->willReturn($objectManager);

        return $context;
    }

    protected function rawFactory(): RawFactory
    {
        $raw = $this->createMock(Raw::class);
        $raw->method('setContents')->willReturnCallback(function ($contents) use ($raw) {
            $this->rawContents = (string)$contents;
            if (preg_match('/<meta http-equiv="refresh" content="0;url=([^"]*)">/', $this->rawContents, $match)) {
                $this->redirectedTo = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }

            return $raw;
        });
        $raw->method('setHttpResponseCode')->willReturnCallback(function ($code) use ($raw) {
            $this->rawCode = (int)$code;

            return $raw;
        });
        $raw->method('setHeader')->willReturnSelf();

        $factory = $this->createMock(RawFactory::class);
        $factory->method('create')->willReturn($raw);

        return $factory;
    }
}
