<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);
namespace Scandiweb\Mcp\Model\Record;

use Magento\Framework\AuthorizationInterface;
use Scandiweb\Mcp\Model\Api\RoutePolicy;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Grid\GridPolicy;
use Scandiweb\Mcp\Model\Privacy\CustomerDataGuard;

/**
 * Which records without an API the AI may read and, one type at a time, propose changes to.
 */
class RecordPolicy
{
    /** A repository does not say which permission it needs. */
    private const RESOURCE = 'Magento_Backend::all';
    /** Of Magento's own records only these; the rest has tools with proper checks, or is internal. */
    private const CORE = ['Magento_Search/SynonymGroup', 'Magento_Eav/AttributeGroup'];
    private const BLOCKED_NAMES = '/licen[cs]e|instance(data|hash)|api_?key|ftp|webhook|integration$/i';
    private const SECRET_FIELD = '/passw|secret|token|credential|api_?key|private_?key|public_?key|licen[cs]e|encrypt|(^|_)(hash|salt|pin|cvv|signature)$/i';

    /** A record that belongs to a customer, company or order is about them, whatever it is called. */
    private const OWNER_FIELD = '/(^|_)(customer|company|order|quote|subscriber|user|admin)_?ids?$/i';

    public function __construct(
        private readonly AuthorizationInterface $authorization,
        private readonly Config $config,
        private readonly RoutePolicy $routes,
        private readonly RecordFields $fields
    ) {
    }

    public function readDenial(array $type): ?string
    {
        if (!$this->config->isApiBridgeEnabled()) {
            return 'The REST bridge is switched off on this store; it also covers these records.';
        }
        if (self::isBlocked($type)) {
            return 'These records are never available through the AI connector (security).';
        }
        if (str_starts_with($type['module'], 'Magento_') && !in_array($type['name'], self::CORE, true)) {
            return 'These are Magento\'s own records; use the dedicated tools or api_routes_search.';
        }
        if (!$this->routes->isEnabledInStore(['method' => 'GET', 'url' => '/V1/admin-record/' . $type['name']])) {
            return sprintf('These records are not enabled for the AI connector on this store (allowed REST bridge routes: add "GET /V1/admin-record/%s").', $type['name']);
        }
        if (!$this->authorization->isAllowed(self::RESOURCE)) {
            return 'This extension does not say which permission its records need, so only an admin with full access can use them.';
        }
        if ($this->config->isCustomerDataHidden() && $this->isAboutPeople($type)) {
            return CustomerDataGuard::REASON;
        }
        return null;
    }

    public function writeDenial(array $type): ?string
    {
        if ($reason = $this->readDenial($type)) {
            return $reason;
        }
        foreach ($this->config->getWritableRecords() as $pattern) {
            if (fnmatch($pattern, $type['name'])) {
                return null;
            }
        }
        return sprintf('Changing these records is switched off. A person can allow it in Stores → Configuration → Scandiweb → '
            . 'Scandiweb AI Connector for Magento → REST bridge → "Records the AI may propose changes to": add the line %s', $type['name']);
    }

    public static function isBlocked(array $type): bool
    {
        return preg_match(self::BLOCKED_NAMES, $type['name']) === 1
            || GridPolicy::isBlocked(['name' => (string)strrchr($type['name'], '/'), 'modules' => [$type['module']]]);
    }

    public static function isSecret(string $field): bool
    {
        return (bool)preg_match(self::SECRET_FIELD, $field);
    }

    /** Secrets are left out for every role. */
    public static function withoutSecrets(array $values): array
    {
        foreach ($values as $field => $value) {
            if (is_string($field) && self::isSecret($field) && $value !== null && $value !== '') {
                $values[$field] = '[secret, not shown]';
            } elseif (is_array($value)) {
                $values[$field] = self::withoutSecrets($value);
            }
        }
        return $values;
    }

    private function isAboutPeople(array $type): bool
    {
        $fields = array_keys($this->fields->describe($type['entity']));
        return GridPolicy::isCustomerGrid(['name' => strtolower($type['name']), 'provider_module' => $type['module'], 'providers' => [$type['class']]])
            || preg_grep(self::OWNER_FIELD, $fields)
            || (!str_starts_with($type['module'], 'Magento_') && GridPolicy::personal($fields) !== []);
    }
}
