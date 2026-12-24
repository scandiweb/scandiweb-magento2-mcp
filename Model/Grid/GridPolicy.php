<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Grid;

use Magento\Framework\AuthorizationInterface;
use Scandiweb\Mcp\Model\Api\RoutePolicy;
use Scandiweb\Mcp\Model\Audit\SensitiveDataScrubber;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Privacy\CustomerDataGuard;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

/**
 * Which grids an admin may read through the AI, and which of their columns.
 */
class GridPolicy
{
    private const BLOCKED_MODULES = '/^(Magento_(Integration|User|TwoFactorAuth|AdminAdobeIms|LoginAsCustomer|Webapi)|Scandiweb_Mcp$)/';
    private const BLOCKED_NAMES = '/token|passw|secret|credential|api_?key|vault|oauth|two_?factor|(^|_)(credit_?)?cards?(_|$)/i';
    /** Free text with names and addresses hides in logs, as in health_log_read. Not "catalog" or "blog". */
    private const LOG_NAMES = '/(?<!cata|b)logs?(_|$)/i';
    /** Match the customer pattern but hold no person. */
    private const NO_PEOPLE = ['customer_group_listing'];
    /** "name" alone is a person only next to one of these. */
    private const GENERIC = '/^name$/i';

    public function __construct(
        private readonly AuthorizationInterface $authorization,
        private readonly Config $config,
        private readonly RoutePolicy $routes,
        private readonly PiiMasker $piiMasker
    ) {
    }

    /**
     * @param array{name: string, modules: string[], provider_module: string, providers: string[], acl: string[], pages: array<int, array{resources: string[]}>} $grid
     * @return string|null why the current admin cannot read the grid, or null when allowed
     */
    public function denialReason(array $grid): ?string
    {
        if (self::isBlocked($grid)) {
            return 'This grid is never available through the AI connector (security).';
        }
        // The bridge's allowed routes also cover grids: "GET /V1/admin-grid/*".
        if (!$this->routes->isEnabledInStore(['method' => 'GET', 'url' => '/V1/admin-grid/' . $grid['name']])) {
            return sprintf('This grid is not enabled for the AI connector on this store (allowed REST bridge routes: add "GET /V1/admin-grid/%s").', $grid['name']);
        }
        if ($this->config->isCustomerDataHidden() && self::isCustomerGrid($grid)) {
            return CustomerDataGuard::REASON;
        }
        return $this->aclReason($grid);
    }

    public static function isBlocked(array $grid): bool
    {
        return (bool)preg_match(self::BLOCKED_NAMES, $grid['name'])
            || (bool)array_filter($grid['modules'], static fn(string $m): bool => (bool)preg_match(self::BLOCKED_MODULES, $m));
    }

    public static function isCustomerGrid(array $grid): bool
    {
        if (preg_match(self::LOG_NAMES, $grid['name'])) {
            return true;
        }
        if (in_array($grid['name'], self::NO_PEOPLE, true)) {
            return false;
        }
        // Other modules only add columns to it; personalColumns() judges those.
        return CustomerDataGuard::isCustomerRoute([
            'url' => $grid['name'],
            'class' => (self::isCore($grid) ? 'Magento\\' : '') . implode(' ', array_merge([$grid['provider_module']], $grid['providers'])),
        ]);
    }

    private static function isCore(array $grid): bool
    {
        return str_starts_with($grid['provider_module'], 'Magento_');
    }

    private function aclReason(array $grid): ?string
    {
        if ($grid['acl']) {
            foreach ($grid['acl'] as $resource) {
                if (!$this->authorization->isAllowed($resource)) {
                    return sprintf('Your admin role does not have %s.', $resource);
                }
            }
            return null;
        }
        // Magento itself shows such a grid to any admin who knows its name, so the page it stands on decides.
        $missing = [];
        foreach ($grid['pages'] as $page) {
            if (!$page['resources']) {
                continue;
            }
            $lacks = array_filter($page['resources'], fn(string $r): bool => !$this->authorization->isAllowed($r));
            if (!$lacks) {
                return null;
            }
            $missing = array_merge($missing, $lacks);
        }
        if ($this->authorization->isAllowed('Magento_Backend::all')) {
            return null;
        }
        return $missing
            ? sprintf('Your admin role does not have %s.', implode(', ', array_unique($missing)))
            : 'This grid does not say which permission it needs, so only an admin with full access can read it.';
    }

    /**
     * @param string[] $columns
     * @return string[] the columns whose values must not reach this connection
     */
    public function personalColumns(array $columns): array
    {
        return $this->piiMasker->canSeePii() ? [] : self::personal($columns);
    }

    /** @param string[] $columns */
    public static function personal(array $columns): array
    {
        $generic = array_filter($columns, static fn(string $c): bool => (bool)preg_match(self::GENERIC, $c));
        $personal = array_filter(array_diff($columns, $generic), static fn(string $c): bool => SensitiveDataScrubber::isPersonal($c));
        return array_values($personal ? array_merge($personal, $generic) : []);
    }

    /** With customer data hidden, an extension's list of people is refused whole: its other columns are unknown. */
    public function refusesPeople(array $grid, array $columns): bool
    {
        return $this->config->isCustomerDataHidden() && !self::isCore($grid) && self::personal($columns) !== [];
    }
}
