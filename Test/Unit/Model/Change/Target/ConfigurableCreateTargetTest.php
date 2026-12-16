<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model\Change\Target;

use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Change\Target\ConfigurableCreateTarget;

class ConfigurableCreateTargetTest extends TestCase
{
    public function testVariantSkusAndUrlKeysAreSlugs(): void
    {
        $this->assertSame('tee-dark-blue-xl', ConfigurableCreateTarget::slug('TEE Dark Blue / XL'));
        $this->assertSame('variant', ConfigurableCreateTarget::slug('***'));
    }
}
