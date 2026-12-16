<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Controller\Adminhtml\Connect;

use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Controller\Adminhtml\Connect\Post;

class ImageHostsTest extends TestCase
{
    public function testHostsAreCleanedAndDeduplicated(): void
    {
        $this->assertSame(['cdn.example.com', 'images.shop.co.uk'], Post::hosts(" https://CDN.example.com/, images.shop.co.uk\ncdn.example.com "));
    }

    /** @dataProvider bad */
    public function testNonHostsAreRefused(string $input): void
    {
        $this->expectException(LocalizedException::class);
        Post::hosts($input);
    }

    public static function bad(): array
    {
        return [[''], ['localhost'], ['10.0.0.1'], ['cdn.example.com/path'], ['*.example.com'], ['exa mple']];
    }
}
