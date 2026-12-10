<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Router;

use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\RouterInterface;
use Scandiweb\Mcp\Controller\Oauth\AuthorizationServerMetadata;
use Scandiweb\Mcp\Controller\Oauth\ProtectedResourceMetadata;

/**
 * Routes the root OAuth discovery documents, which live at /.well-known/* (a path
 * the standard front-name router can't reach because of the leading dot).
 *
 * The two paths are always routed, also while OAuth is switched off: the
 * controllers then answer 404 themselves. Falling through to Magento's own 404
 * would let the page cache keep that 404 and go on serving it after OAuth is
 * switched on, because saving configuration does not flush the page cache.
 */
class WellKnownRouter implements RouterInterface
{
    private const ROUTE_MAP = [
        'oauth-protected-resource'   => ProtectedResourceMetadata::class,
        'oauth-authorization-server' => AuthorizationServerMetadata::class,
    ];

    public function __construct(private ActionFactory $actionFactory)
    {
    }

    public function match(RequestInterface $request): ?ActionInterface
    {
        $identifier = trim($request->getPathInfo(), '/');
        if (!str_starts_with($identifier, '.well-known/')) {
            return null;
        }

        $path = rtrim(substr($identifier, strlen('.well-known/')), '/');
        if (!isset(self::ROUTE_MAP[$path])) {
            return null;
        }

        return $this->actionFactory->create(self::ROUTE_MAP[$path]);
    }
}
