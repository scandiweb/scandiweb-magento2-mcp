<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\StoreConfig;

use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Config\Model\Config\Structure;
use Magento\Config\Model\Config\Structure\Element\Field;
use Magento\Config\Model\Config\TypePool;
use Magento\Framework\App\Config\ScopeCodeResolver;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\StoreConfig\FieldResolver;

class FieldResolverTest extends TestCase
{
    /** @dataProvider paths */
    public function testOnlyPageChoicesOfTheWebSectionAreWritable(string $path, bool $writable): void
    {
        $field = $this->createMock(Field::class);
        $field->method('getType')->willReturn('select');
        $field->method('getOptions')->willReturn([['value' => 'home', 'label' => 'Home']]);
        $field->method('getData')->willReturn([]);
        $structure = $this->createMock(Structure::class);
        $structure->method('getElementByConfigPath')->willReturn($field);
        $resolver = new FieldResolver(
            $structure,
            $this->createMock(TypePool::class),
            $this->createMock(SettingChecker::class),
            $this->createMock(ScopeCodeResolver::class)
        );

        $this->assertSame($writable, $resolver->resolve($path)['writable']);
    }

    public static function paths(): array
    {
        return [
            'homepage' => ['web/default/cms_home_page', true],
            '404 page' => ['web/default/cms_no_route', true],
            'default web URL' => ['web/default/front', false],
            'HTTPS' => ['web/secure/use_in_frontend', false],
            'cookies' => ['web/cookie/cookie_httponly', false],
            'admin' => ['admin/security/use_form_key', false],
        ];
    }
}
