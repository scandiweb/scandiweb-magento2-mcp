<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Compat;

/**
 * Small constraint language for Magento versions, used by tool requirements and the remote policy.
 *
 *   ">=2.4.7"          2.4.7 and later, patches included (2.4.7-p10 > 2.4.7 in version_compare)
 *   ">=2.4.6 <2.4.8"   all terms must hold
 *   "2.4.8"            the whole 2.4.8 line: 2.4.8, 2.4.8-p1 …
 *   "2.4.7-p3"         exactly that release
 *   "2.4.6 || 2.4.9"   either side
 */
final class VersionConstraint
{
    private const VERSION = '/^\d+\.\d+(?:\.\d+)?(?:-[0-9A-Za-z.]+)?$/';
    private const TERM = '/^(>=|<=|!=|==|=|>|<)?(\d+\.\d+(?:\.\d+)?(?:-[0-9A-Za-z.]+)?)$/';

    public static function isVersion(string $version): bool
    {
        return (bool)preg_match(self::VERSION, $version);
    }

    public static function isValid(string $constraint): bool
    {
        return self::parse($constraint) !== null;
    }

    /**
     * @return bool|null null when the constraint or the version cannot be read
     */
    public static function matches(string $version, string $constraint): ?bool
    {
        $alternatives = self::parse($constraint);
        if ($alternatives === null || !self::isVersion($version)) {
            return null;
        }
        foreach ($alternatives as $terms) {
            $all = true;
            foreach ($terms as [$op, $target]) {
                if (!self::term($version, $op, $target)) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                return true;
            }
        }
        return false;
    }

    /** "2.4.7-p10" → "2.4.7" */
    public static function line(string $version): string
    {
        return preg_match('/^(\d+\.\d+(?:\.\d+)?)/', $version, $m) ? $m[1] : $version;
    }

    /** Plain-language form for "needs …" messages. */
    public static function describe(string $constraint): string
    {
        $parsed = self::parse($constraint);
        if ($parsed !== null && count($parsed) === 1 && count($parsed[0]) === 1) {
            [$op, $v] = $parsed[0][0];
            return match ($op) {
                '>=' => "Magento $v or newer",
                '>' => "Magento newer than $v",
                '<' => "Magento older than $v",
                '<=' => "Magento $v or older",
                '!=' => "a Magento version other than $v",
                default => "Magento $v",
            };
        }
        return 'Magento ' . trim($constraint);
    }

    /**
     * @return array<int, array<int, array{0: string, 1: string}>>|null
     */
    private static function parse(string $constraint): ?array
    {
        $alternatives = [];
        foreach (explode('||', $constraint) as $alternative) {
            $terms = [];
            foreach (preg_split('/\s+/', trim($alternative), -1, PREG_SPLIT_NO_EMPTY) as $term) {
                if (!preg_match(self::TERM, $term, $m)) {
                    return null;
                }
                $terms[] = [$m[1] === '' ? '' : $m[1], $m[2]];
            }
            if ($terms === []) {
                return null;
            }
            $alternatives[] = $terms;
        }
        return $alternatives;
    }

    private static function term(string $version, string $op, string $target): bool
    {
        if ($op === '') {
            // A bare release without a suffix means its whole line; with a suffix, exactly that release.
            return str_contains($target, '-')
                ? version_compare($version, $target, '==')
                : self::line($version) === $target || str_starts_with(self::line($version), $target . '.');
        }
        return version_compare($version, $target, $op === '=' ? '==' : $op);
    }
}
