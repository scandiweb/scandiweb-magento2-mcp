<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\Router;

use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\Action\Forward;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\RouterInterface;

/**
 * frontName cannot start with a dot, so /.well-known/* is mapped here.
 * RFC 9728 also allows the resource path as a suffix (/.well-known/oauth-protected-resource/rest/V1/mcp).
 */
class MetadataPaths implements RouterInterface
{
    private const MAP = [
        '/.well-known/oauth-authorization-server' => 'authorizationServer',
        '/.well-known/openid-configuration' => 'authorizationServer',
        '/.well-known/oauth-protected-resource' => 'protectedResource',
    ];

    public function __construct(private readonly ActionFactory $actionFactory)
    {
    }

    public function match(RequestInterface $request): ?ActionInterface
    {
        $path = rtrim((string)$request->getPathInfo(), '/');
        foreach (self::MAP as $prefix => $action) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                // Rewrite to the internal route; otherwise this router matches again on every forward.
                $request->setPathInfo('/scandiweb_mcp/wellknown/' . $action);
                return $this->actionFactory->create(Forward::class);
            }
        }
        return null;
    }
}
