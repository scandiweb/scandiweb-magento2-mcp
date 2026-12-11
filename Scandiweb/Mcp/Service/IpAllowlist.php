<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Service;

use Scandiweb\Mcp\Model\Config;

/**
 * The "Allowed IP Addresses" setting: exact addresses and CIDR ranges, IPv4 and
 * IPv6. An empty list allows every address. An entry that cannot be parsed
 * matches nothing, so a typo can only ever tighten the list.
 */
class IpAllowlist
{
    public function __construct(private Config $config)
    {
    }

    public function isAllowed(?string $ip): bool
    {
        $rules = $this->config->getAllowedIps();
        if ($rules === []) {
            return true;
        }
        if ($ip === null || $ip === '') {
            return false;
        }
        foreach ($rules as $rule) {
            if ($this->matches($ip, $rule)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether $ip equals $rule (an address) or falls inside it (a CIDR range).
     */
    public function matches(string $ip, string $rule): bool
    {
        $address = $this->pack($ip);
        if ($address === null) {
            return false;
        }

        $rule = trim($rule);
        $bits = null;
        if (str_contains($rule, '/')) {
            [$rule, $prefix] = explode('/', $rule, 2);
            if ($prefix === '' || !ctype_digit($prefix)) {
                return false;
            }
            $bits = (int)$prefix;
        }

        // An exact rule is normalised like the address; a range keeps its own family.
        $network = $bits === null ? $this->pack($rule) : @inet_pton($rule);
        if (!is_string($network) || strlen($network) !== strlen($address)) {
            return false; // unparsable, or an IPv4 rule against an IPv6 address (and vice versa)
        }

        $maxBits = strlen($network) * 8;
        if ($bits === null) {
            $bits = $maxBits;
        }
        if ($bits > $maxBits) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);
        if ($fullBytes > 0 && strncmp($address, $network, $fullBytes) !== 0) {
            return false;
        }

        $remainder = $bits % 8;
        if ($remainder === 0) {
            return true;
        }
        $mask = 0xFF << (8 - $remainder) & 0xFF;

        return (ord($address[$fullBytes]) & $mask) === (ord($network[$fullBytes]) & $mask);
    }

    /**
     * Binary form of an address. An IPv4-mapped IPv6 address (::ffff:203.0.113.7),
     * which dual-stack servers report for IPv4 clients, is reduced to plain IPv4 so
     * it matches IPv4 rules.
     */
    private function pack(string $ip): ?string
    {
        $packed = @inet_pton(trim($ip));
        if ($packed === false) {
            return null;
        }
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return substr($packed, 12);
        }

        return $packed;
    }
}
