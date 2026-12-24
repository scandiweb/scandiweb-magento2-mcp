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

/** Magento 2.4.4 and 2.4.5 cannot generate interceptors for methods with a union or intersection return type. */
class ReturnTypeTest extends TestCase
{
    public function testNoInterceptableMethodReturnsAUnionType(): void
    {
        $root = dirname(__DIR__, 4);
        $found = [];
        $checked = 0;
        foreach (['Api', 'Block', 'Console', 'Controller', 'Cron', 'Model', 'Observer', 'Plugin', 'Setup', 'Tool'] as $dir) {
            if (!is_dir("$root/$dir")) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$dir", \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $checked++;
                $code = (string)file_get_contents($file->getPathname());
                preg_match_all('/public\s+function\s+(\w+)\s*\([^{;]*\)\s*:\s*[\\\\\w]+\s*[|&]/', $code, $matches);
                foreach ($matches[1] as $method) {
                    $found[] = substr($file->getPathname(), strlen($root) + 1) . '::' . $method;
                }
            }
        }
        $this->assertGreaterThan(100, $checked);
        $this->assertSame([], $found);
    }
}
