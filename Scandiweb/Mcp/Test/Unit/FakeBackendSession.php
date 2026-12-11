<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit;

use Magento\Backend\Model\Session;

/**
 * The admin session with its storage replaced by an array. The real class reads
 * and writes through magic set/get/uns calls, which a PHPUnit mock cannot stub
 * without deprecated APIs.
 */
class FakeBackendSession extends Session
{
    /** @var array<string,mixed> */
    public array $values = [];

    public function __construct()
    {
        // No PHP session: the parent constructor would start one.
    }

    public function getData($key = '', $clear = false)
    {
        $value = $this->values[$key] ?? null;
        if ($clear) {
            unset($this->values[$key]);
        }

        return $value;
    }

    public function __call($method, $args)
    {
        $key = $method === 'setData' || $method === 'unsetData'
            ? (string)$args[0]
            : strtolower((string)preg_replace('/(?<!^)[A-Z]/', '_$0', substr($method, 3)));

        switch (substr($method, 0, 3)) {
            case 'set':
                $this->values[$key] = $method === 'setData' ? ($args[1] ?? null) : ($args[0] ?? null);

                return $this;
            case 'uns':
                unset($this->values[$key]);

                return $this;
            case 'has':
                return isset($this->values[$key]);
            default:
                return $this->values[$key] ?? null;
        }
    }
}
