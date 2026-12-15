<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use Magento\Catalog\Api\Data\ProductAttributeInterface;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Eav\Api\Data\AttributeOptionInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Change\Target\ProductAttributeRules;

class ProductAttributeRulesTest extends TestCase
{
    private function rules(): ProductAttributeRules
    {
        $repo = $this->createMock(ProductAttributeRepositoryInterface::class);
        $repo->method('get')->willReturnCallback(function (string $code) {
            $defs = [
                'mu_base_price' => ['decimal', 'price'],
                'brand' => ['int', 'select'],
                'gallery_x' => ['varchar', 'gallery'],
                'created_at' => ['static', 'date'],
                'pack_size' => ['decimal', 'text'],
                'pieces' => ['int', 'text'],
                'nickname' => ['varchar', 'text'],
            ];
            if (!isset($defs[$code])) {
                throw new NoSuchEntityException(__('no'));
            }
            $a = $this->createMock(ProductAttributeInterface::class);
            $a->method('getBackendType')->willReturn($defs[$code][0]);
            $a->method('getFrontendInput')->willReturn($defs[$code][1]);
            $opts = [];
            foreach (['' => ' ', '10' => 'Nike', '11' => 'Regatta'] as $v => $l) {
                $o = $this->createMock(AttributeOptionInterface::class);
                $o->method('getValue')->willReturn((string)$v);
                $o->method('getLabel')->willReturn($l);
                $opts[] = $o;
            }
            $a->method('getOptions')->willReturn($opts);
            return $a;
        });
        return new ProductAttributeRules($repo);
    }

    public function testAllowedKinds(): void
    {
        $r = $this->rules();
        $this->assertSame(['kind' => 'price', 'options' => []], $r->resolve('mu_base_price'));
        $this->assertSame(['kind' => 'option', 'options' => ['10' => 'Nike', '11' => 'Regatta']], $r->resolve('brand'));
        $this->assertSame('number', $r->resolve('pack_size')['kind'], 'text input on a decimal column compares as a number');
        $this->assertSame('number', $r->resolve('pieces')['kind']);
        $this->assertSame('text', $r->resolve('nickname')['kind']);
    }

    public function testRefused(): void
    {
        $r = $this->rules();
        foreach (['custom_layout_update', 'url_key', 'tax_class_id', 'custom_design_new'] as $code) {
            $this->assertIsString($r->resolve($code), $code);
        }
        $this->assertSame('no such product attribute', $r->resolve('nope'));
        $this->assertSame('static attribute', $r->resolve('created_at'));
        $this->assertStringContainsString('unsupported', $r->resolve('gallery_x'));
    }
}
