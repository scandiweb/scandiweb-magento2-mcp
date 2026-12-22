<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Privacy;

use Scandiweb\Mcp\Model\Config;

/**
 * The store-wide "Keep customer data away from the AI" switch. It overrides every admin role: while it is on, no
 * connection gets customer data, whatever the connected admin may see in Magento.
 */
class CustomerDataGuard
{
    public const HIDDEN = '[hidden]';
    public const REASON = 'This store keeps customer data away from AI (Stores → Configuration → Scandiweb → Scandiweb AI Connector for Magento → Customer data). '
        . 'It applies to every admin role; use the Magento admin for customer details.';

    /** Logs are here because names and addresses in free text cannot be recognised. */
    private const BLOCKED_TOOLS = '/^customer_|^sales_order_address_update$|^health_log_read$/';

    /** REST routes and services about people; matched on the URL and the service class. */
    private const BLOCKED_ROUTES = '/customer|cart(?!price)|quote|address|newsletter|subscri|compan(y|ies)|\/teams?\b|review|[\/\\\\]rma|return|gift|wishlist|requisition|'
        . 'contact|loyalt|reward|storecredit|balance|gdpr|privacy|abandon|vault|paymenttoken/i';
    /** Names that match above but hold no person: customer group definitions. */
    private const ALLOWED_ROUTES = '#^/V1/customerGroups(/|$)#';
    /** Third-party services have field names we cannot know, so anything near orders or people is refused. */
    private const THIRD_PARTY_ROUTES = '/order|invoice|shipment|credit|user|account|person|people|\bleads?\b|forms?\b|ticket|message|chat|\bsms|e-?mail|booking|appointment|pickup|deliver/i';

    public function __construct(private readonly Config $config)
    {
    }

    public function isHidden(): bool
    {
        return $this->config->isCustomerDataHidden();
    }

    public function toolReason(string $toolName): ?string
    {
        return $this->isHidden() && preg_match(self::BLOCKED_TOOLS, $toolName) ? self::REASON : null;
    }

    public static function isCustomerRoute(array $route): bool
    {
        $url = (string)$route['url'];
        if (preg_match(self::ALLOWED_ROUTES, $url)) {
            return false;
        }
        $subject = $url . ' ' . $route['class'];
        return (bool)preg_match(self::BLOCKED_ROUTES, $subject)
            || (!str_starts_with((string)$route['class'], 'Magento\\') && preg_match(self::THIRD_PARTY_ROUTES, $subject));
    }
}
