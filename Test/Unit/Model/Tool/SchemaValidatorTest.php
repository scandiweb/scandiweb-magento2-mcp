<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Tool;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Tool\SchemaValidator;

class SchemaValidatorTest extends TestCase
{
    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
            'page_size' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
            'status' => ['type' => 'string', 'enum' => ['pending', 'complete']],
            'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 3],
            'active' => ['type' => 'boolean'],
        ],
        'required' => ['sku'],
        'additionalProperties' => false,
    ];

    public function testValidArguments(): void
    {
        $this->assertSame([], (new SchemaValidator())->validate(
            ['sku' => 'ABC', 'page_size' => 10, 'status' => 'pending', 'ids' => [1, 2], 'active' => true],
            self::SCHEMA
        ));
    }

    public function testErrorsAreReported(): void
    {
        $errors = (new SchemaValidator())->validate(
            ['page_size' => 500, 'status' => 'other', 'ids' => [1, 'x', 3, 4], 'active' => 'yes', 'extra' => 1],
            self::SCHEMA
        );
        $joined = implode("\n", $errors);
        foreach (['sku', 'page_size', 'status', 'ids', 'active', 'extra'] as $field) {
            $this->assertStringContainsString($field, $joined);
        }
    }

    public function testTypeListAllowsNullToClearAValue(): void
    {
        $schema = ['type' => 'object', 'properties' => ['special_price' => ['type' => ['number', 'null'], 'minimum' => 0]]];
        $v = new SchemaValidator();
        $this->assertSame([], $v->validate(['special_price' => null], $schema));
        $this->assertSame([], $v->validate(['special_price' => 9.5], $schema));
        $this->assertStringContainsString('number or null', implode('', $v->validate(['special_price' => 'x'], $schema)));
    }

    public function testIntegerRejectsFloatsAndNumericStrings(): void
    {
        $v = new SchemaValidator();
        $this->assertNotEmpty($v->validate(['sku' => 'a', 'page_size' => 1.5], self::SCHEMA));
        $this->assertNotEmpty($v->validate(['sku' => 'a', 'page_size' => '5'], self::SCHEMA));
    }

    public function testDateFormats(): void
    {
        $v = new SchemaValidator();
        $date = ['type' => 'string', 'format' => 'date'];
        $dt = ['type' => 'string', 'format' => 'datetime'];
        $this->assertSame([], $v->validate('2026-02-28', $date));
        $this->assertNotEmpty($v->validate('2026-13-45', $date));
        $this->assertNotEmpty($v->validate('2026-02-30', $date));
        $this->assertNotEmpty($v->validate('2026-2-3', $date));
        $this->assertNotEmpty($v->validate('2026-02-28 10:00:00', $date));
        $this->assertSame([], $v->validate('2026-02-28 10:00:00', $dt));
        $this->assertSame([], $v->validate('2026-02-28', $dt));
        $this->assertNotEmpty($v->validate('2026-02-28 25:00:00', $dt));
        $this->assertNotEmpty($v->validate('yesterday', $dt));
        $this->assertNotEmpty($v->validate("2026-02-28' OR 1=1", $dt));
    }
}
