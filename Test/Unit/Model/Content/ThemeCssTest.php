<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Content;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Content\ThemeCss;

class ThemeCssTest extends TestCase
{
    private const CSS = '*,:before{--tw-ring-color:red}.border-red-500{border-color:red}.text-red-800,.p-4{padding:1rem}'
        . '.md\:flex{display:flex}.w-1\/2{width:50%}.hover\:bg-blue-500:hover{background:blue}';

    public function testCompiledSelectorsAreRecognisedIncludingEscapedOnes(): void
    {
        foreach (['border-red-500', 'text-red-800', 'p-4', 'md:flex', 'w-1/2', 'hover:bg-blue-500'] as $class) {
            $this->assertTrue(ThemeCss::defines(self::CSS, $class), $class);
        }
        foreach (['border-red-300', 'p-40', 'md:grid', 'border-red-50'] as $class) {
            $this->assertFalse(ThemeCss::defines(self::CSS, $class), $class);
        }
    }
}
