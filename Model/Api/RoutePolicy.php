<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Api;

use Magento\Framework\AuthorizationInterface;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Privacy\CustomerDataGuard;

/**
 * Three gates for a REST route through the bridge: never on the blocklist, enabled by the store admin,
 * and allowed by the route's own ACL for this admin's role.
 */
class RoutePolicy
{
    private const BLOCKED_URL = [
        '#^/V1/integration/#', '#token#i', '#^/V1/tfa#', '#^/V1/mcp#', '#^/async/#', '#bulk#i',
        '#/mine(/|$)#', '#^/V1/guest-#', '#/me(/|$)#', '#^/V1/modules#', '#password#i',
    ];
    private const BLOCKED_CLASS = [
        'Magento\\Integration\\', 'Magento\\User\\', 'Magento\\TwoFactorAuth\\', 'Magento\\Webapi\\',
        'Magento\\AdminAdobeIms', 'Magento\\LoginAsCustomer', 'Scandiweb\\Mcp\\',
        // Event/webhook subscriptions can stream store data to an outside URL.
        'Magento\\AdobeCommerceEventsClient', 'Magento\\AdobeCommerceWebhooks', 'Magento\\AdobeIoEventsClient',
    ];

    public function __construct(
        private readonly AuthorizationInterface $authorization,
        private readonly Config $config
    ) {
    }

    public function blockedReason(array $route): ?string
    {
        foreach (self::BLOCKED_URL as $pattern) {
            if (preg_match($pattern, $route['url'])) {
                return 'This route is never available through the AI connector (security).';
            }
        }
        foreach (self::BLOCKED_CLASS as $prefix) {
            if (str_starts_with($route['class'], $prefix)) {
                return 'This service is never available through the AI connector (security).';
            }
        }
        if (in_array('self', $route['resources'], true) || $route['forced'] !== []) {
            return 'Customer-own routes are not available to admin connections.';
        }
        if ($route['method'] !== 'GET' && in_array('anonymous', $route['resources'], true)) {
            return 'Anonymous write routes (registration, guest carts) are not available.';
        }
        return null;
    }

    /**
     * What the URL check cannot see: a password hash in a customer save, or an online (gateway) refund or capture.
     *
     * @return string|null why this body is refused, or null when allowed
     */
    public static function bodyDenialReason(array $body): ?string
    {
        foreach (self::walk($body) as $key => $value) {
            $key = strtolower(str_replace('_', '', (string)$key));
            if (str_contains($key, 'password')) {
                return 'Passwords cannot be set or changed through the AI connector (security).';
            }
            if (in_array($key, ['isonline', 'capture', 'online'], true) && filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
                return 'Online refunds or captures through the payment gateway are not available through the AI connector; '
                    . 'use an offline credit memo (sales_order_creditmemo_create) and refund in the payment provider by hand.';
            }
        }
        return null;
    }

    /** @return \Generator<string, mixed> every key and value at any depth */
    private static function walk(array $data): \Generator
    {
        foreach ($data as $key => $value) {
            yield (string)$key => $value;
            if (is_array($value)) {
                yield from self::walk($value);
            }
        }
    }

    public function isEnabledInStore(array $route): bool
    {
        foreach ($this->config->getApiBridgeAllowedRoutes() as $rule) {
            [$method, $pattern] = array_pad(preg_split('/\s+/', $rule, 2) ?: [], 2, '');
            if ($pattern === '') {
                continue;
            }
            if (($method === '*' || strtoupper($method) === $route['method']) && fnmatch($pattern, $route['url'])) {
                return true;
            }
        }
        return false;
    }

    public function aclAllowed(array $route): bool
    {
        foreach ($route['resources'] as $resource) {
            if ($resource === 'anonymous') {
                continue;
            }
            if (!$this->authorization->isAllowed($resource)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return string|null why the current admin cannot use the route, or null when allowed
     */
    public function denialReason(array $route): ?string
    {
        if (!$this->config->isApiBridgeEnabled()) {
            return 'The REST bridge is switched off on this store.';
        }
        if ($reason = $this->blockedReason($route)) {
            return $reason;
        }
        if ($this->config->isCustomerDataHidden() && CustomerDataGuard::isCustomerRoute($route)) {
            return CustomerDataGuard::REASON;
        }
        if (!$this->isEnabledInStore($route)) {
            return sprintf('%s %s is not enabled for the AI connector on this store (Stores → Configuration → Scandiweb AI Connector for Magento → REST bridge).', $route['method'], $route['url']);
        }
        if (!$this->aclAllowed($route)) {
            return sprintf('Your admin role does not have %s.', implode(', ', $route['resources']));
        }
        return null;
    }
}
