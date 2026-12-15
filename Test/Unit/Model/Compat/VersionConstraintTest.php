<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Compat;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Compat\VersionConstraint;

class VersionConstraintTest extends TestCase
{
    /**
     * @dataProvider cases
     */
    public function testMatches(string $version, string $constraint, ?bool $expected): void
    {
        $this->assertSame($expected, VersionConstraint::matches($version, $constraint));
    }

    public static function cases(): array
    {
        return [
            'patch counts as newer' => ['2.4.7-p10', '>=2.4.7', true],
            'patch is older than next line' => ['2.4.7-p10', '<2.4.8', true],
            'range inside' => ['2.4.7-p3', '>=2.4.6 <2.4.8', true],
            'range outside' => ['2.4.8', '>=2.4.6 <2.4.8', false],
            'bare line matches its patches' => ['2.4.8-p5', '2.4.8', true],
            'bare line is not a prefix match' => ['2.4.10', '2.4.1', false],
            'two-part line' => ['2.4.9', '2.4', true],
            'exact patch' => ['2.4.7-p3', '2.4.7-p3', true],
            'other patch' => ['2.4.7-p4', '2.4.7-p3', false],
            'alternatives' => ['2.4.9', '2.4.6 || 2.4.9', true],
            'ten after nine' => ['2.4.10', '>2.4.9', true],
            'beta before release' => ['2.4.8-beta1', '<2.4.8', true],
            'garbage constraint' => ['2.4.7', 'latest', null],
            'empty constraint' => ['2.4.7', '', null],
            'unknown version' => ['UNKNOWN', '>=2.4.6', null],
            'injection-ish' => ['2.4.7', '>=2.4.6; rm', null],
        ];
    }

    public function testDescribe(): void
    {
        $this->assertSame('Magento 2.4.7 or newer', VersionConstraint::describe('>=2.4.7'));
        $this->assertSame('Magento older than 2.4.9', VersionConstraint::describe('<2.4.9'));
        $this->assertSame('Magento 2.4.8', VersionConstraint::describe('2.4.8'));
        $this->assertSame('Magento >=2.4.6 <2.4.8', VersionConstraint::describe('>=2.4.6 <2.4.8'));
        $this->assertSame('2.4.7', VersionConstraint::line('2.4.7-p10'));
    }
}
