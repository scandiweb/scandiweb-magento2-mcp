<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);
namespace Scandiweb\Mcp\Test\Unit\Model\Api;

use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Webapi\ServiceInputProcessor;
use Magento\Framework\Webapi\ServiceOutputProcessor;
use Magento\Webapi\Controller\Rest\ParamsOverrider;
use PHPUnit\Framework\TestCase;
use Scandiweb\Mcp\Model\Api\GenericOutput;
use Scandiweb\Mcp\Model\Api\RouteCatalog;
use Scandiweb\Mcp\Model\Api\RouteExecutor;

class RouteExecutorTest extends TestCase
{
    public function testPutBodyGetsTheIdFromThePath(): void
    {
        $overrider = $this->createMock(ParamsOverrider::class);
        $overrider->expects($this->once())->method('overrideRequestBodyIdWithPathParam')
            ->with(['id' => '5'], ['page' => ['title' => 'New']], 'Pages', 'save')
            ->willReturn(['page' => ['title' => 'New', 'id' => '5']]);
        $executor = new RouteExecutor(
            $this->createMock(ObjectManagerInterface::class),
            $this->createMock(ServiceInputProcessor::class),
            $this->createMock(ServiceOutputProcessor::class),
            $this->createMock(RouteCatalog::class),
            $overrider,
            $this->createMock(GenericOutput::class)
        );
        $route = ['class' => 'Pages', 'service_method' => 'save'];
        $this->assertSame('5', $executor->body($route + ['method' => 'PUT'], ['id' => '5'], ['page' => ['title' => 'New']])['page']['id']);
        $this->assertSame(['page' => []], $executor->body($route + ['method' => 'POST'], ['id' => '5'], ['page' => []]));
    }
}
