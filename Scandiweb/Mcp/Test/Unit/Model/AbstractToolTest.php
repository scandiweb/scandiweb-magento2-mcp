<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Model;

use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Registry;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\AbstractTool;

/**
 * What a tool tells the client when something throws: Magento's own messages
 * written for users pass, anything that could carry internals is logged instead.
 */
class AbstractToolTest extends TestCase
{
    /** @var LoggerInterface&MockObject */
    private $logger;

    private AbstractTool $tool;

    protected function setUp(): void
    {
        $this->logger  = $this->createMock(LoggerInterface::class);
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturn($this->logger);

        $this->tool = new class (
            $this->createMock(AclBuilder::class),
            $this->createMock(Registry::class),
            $this->createMock(ModuleManager::class),
            $objectManager
        ) extends AbstractTool {
            public function getDescription(): string
            {
                return 'test';
            }

            public function getInputSchema(): array
            {
                return [];
            }

            public function execute(array $arguments): array
            {
                return [];
            }

            public function report(\Throwable $e): array
            {
                return $this->exceptionError('Save failed', $e);
            }
        };
    }

    /**
     * @dataProvider shownProvider
     */
    public function testMessagesWrittenForUsersAreShown(string $message): void
    {
        $this->logger->expects($this->never())->method('error');

        $result = $this->tool->report(new LocalizedException(new Phrase($message)));

        $this->assertSame('Save failed: ' . $message, $result['error']['message']);
    }

    public static function shownProvider(): array
    {
        return [
            ['The "name" attribute value is empty. Set the attribute and try again.'],
            ['URL key for specified store already exists.'],
            ['See https://example.com/docs/url-keys for the allowed format.'],
            ['Use a relative path such as catalog/category/banner.png and/or an image id.'],
            ['The date must be on or after 10/12/2026.'],
        ];
    }

    /**
     * @dataProvider hiddenProvider
     */
    public function testMessagesThatMayCarryInternalsAreLoggedAndReplaced(\Throwable $e, string $leak): void
    {
        $this->logger->expects($this->once())->method('error');

        $encoded = json_encode($this->tool->report($e), JSON_UNESCAPED_SLASHES);

        $this->assertStringNotContainsString($leak, $encoded);
        $this->assertMatchesRegularExpression('/ref [0-9a-f]{8}/', $encoded);
    }

    public static function hiddenProvider(): array
    {
        $localized = static fn(string $message) => new LocalizedException(new Phrase($message));

        return [
            'path under /var'          => [$localized('Cannot write /var/www/html/pub/media/x.png'), '/var/www'],
            'path under another root'  => [$localized('The directory "/data/web/magento2/pub/media/catalog" cannot be created.'), '/data/web'],
            'path under /opt'          => [$localized('Failed to open (/opt/bitnami/magento/x)'), '/opt/bitnami'],
            'windows path'             => [$localized('Cannot read C:\\inetpub\\magento\\env'), 'inetpub'],
            'php file'                 => [$localized('Error in Foo.php on line 12'), 'Foo.php'],
            'sql state'                => [$localized('SQLSTATE[23000]: Integrity constraint violation'), 'SQLSTATE'],
            'query text'               => [$localized('select entity_id from catalog_product_entity failed'), 'catalog_product_entity'],
            'filesystem exception'     => [new FileSystemException(new Phrase('The file could not be saved.')), 'could not be saved'],
            'not a Magento message'    => [new \RuntimeException('connection to redis-1.internal refused'), 'redis-1.internal'],
            'library invalid argument' => [new \InvalidArgumentException('Unable to unserialize value.'), 'unserialize'],
        ];
    }
}
