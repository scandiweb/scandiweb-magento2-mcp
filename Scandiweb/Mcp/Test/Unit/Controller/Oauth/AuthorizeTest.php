<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Controller\Oauth;

use Magento\Backend\Helper\Data as BackendHelper;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Controller\Oauth\Authorize;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Service\AuthorizationRequestValidator;
use Scandiweb\Mcp\Service\EndpointGuard;
use Scandiweb\Mcp\Service\OAuthStorage;
use Scandiweb\Mcp\Service\Pkce;
use Scandiweb\Mcp\Service\RedirectUriValidator;

/**
 * The public entry point hands a valid request to the admin consent screen and
 * gives nothing — not even the admin URL — to a request that is not valid.
 */
class AuthorizeTest extends TestCase
{
    private const ADMIN_URL = 'https://store.example/secret-admin/mcp/oauth/authorize/key/k3y/';

    /** @var EndpointGuard&MockObject */
    private $guard;

    private ?string $redirectedTo = null;

    private int $rawCode = 200;

    private string $rawContents = '';

    protected function setUp(): void
    {
        $this->guard = $this->createMock(EndpointGuard::class);
    }

    /**
     * @param array<string,mixed> $override
     */
    private function request(array $override = []): void
    {
        $params = array_merge([
            'client_id'             => 'mcp-known',
            'redirect_uri'          => 'https://claude.ai/cb',
            'response_type'         => 'code',
            'state'                 => 'st4te',
            'code_challenge'        => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
            'code_challenge_method' => 'S256',
        ], $override);

        $request = $this->createMock(Http::class);
        $request->method('getParams')->willReturn($params);

        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setUrl')->willReturnCallback(function ($url) use ($redirect) {
            $this->redirectedTo = (string)$url;

            return $redirect;
        });
        $redirectFactory = $this->createMock(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);

        $raw = $this->createMock(Raw::class);
        $raw->method('setHttpResponseCode')->willReturnCallback(function ($code) use ($raw) {
            $this->rawCode = (int)$code;

            return $raw;
        });
        $raw->method('setContents')->willReturnCallback(function ($contents) use ($raw) {
            $this->rawContents = (string)$contents;

            return $raw;
        });
        $raw->method('setHeader')->willReturnSelf();
        $rawFactory = $this->createMock(RawFactory::class);
        $rawFactory->method('create')->willReturn($raw);

        $helper = $this->createMock(BackendHelper::class);
        $helper->method('getUrl')->willReturn(self::ADMIN_URL);

        $storage = $this->createMock(OAuthStorage::class);
        $storage->method('getClient')->willReturnCallback(static fn(string $id) => $id === 'mcp-known'
            ? ['client_id' => 'mcp-known', 'client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/cb']]
            : null);
        $config = $this->createMock(Config::class);
        $config->method('getAllowedRedirectHosts')->willReturn(['claude.ai']);

        (new Authorize(
            $request,
            $redirectFactory,
            $rawFactory,
            $helper,
            $this->guard,
            new AuthorizationRequestValidator($storage, new RedirectUriValidator($config), new Pkce())
        ))->execute();
    }

    public function testValidRequestGoesToTheAdminConsentScreenWithOnlyOauthParameters(): void
    {
        $this->request(['utm_source' => 'x', 'approve' => '1', 'form_key' => 'forged']);

        $this->assertStringStartsWith(self::ADMIN_URL . '?', (string)$this->redirectedTo);
        parse_str((string)parse_url((string)$this->redirectedTo, PHP_URL_QUERY), $forwarded);
        $this->assertSame(
            ['client_id', 'redirect_uri', 'response_type', 'state', 'code_challenge', 'code_challenge_method'],
            array_keys($forwarded)
        );
    }

    /**
     * @dataProvider invalidProvider
     * @param array<string,mixed> $override
     */
    public function testInvalidRequestIsAnsweredHereWithoutRevealingTheAdminUrl(array $override): void
    {
        $this->request($override);

        $this->assertSame(400, $this->rawCode);
        $this->assertNull($this->redirectedTo);
        $this->assertStringNotContainsString('secret-admin', $this->rawContents);
    }

    public static function invalidProvider(): array
    {
        return [
            'no parameters at all'  => [['client_id' => '', 'redirect_uri' => '']],
            'unknown client'        => [['client_id' => 'mcp-nope']],
            'unregistered redirect' => [['redirect_uri' => 'https://attacker.example/cb']],
            'no PKCE'               => [['code_challenge' => '']],
            'array parameter'       => [['client_id' => ['mcp-known']]],
        ];
    }

    public function testDisabledOauthAnswers404(): void
    {
        $this->guard->method('check')->willReturn(EndpointGuard::STATUS_DISABLED);

        $this->request();

        $this->assertSame(404, $this->rawCode);
        $this->assertNull($this->redirectedTo);
    }
}
