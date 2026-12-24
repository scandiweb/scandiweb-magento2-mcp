<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Api;

use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Webapi\ServiceInputProcessor;
use Magento\Framework\Webapi\ServiceOutputProcessor;
use Magento\Webapi\Controller\Rest\ParamsOverrider;

/**
 * Runs a REST route in-process the way Magento's REST controller does (input → service method → output),
 * as the current admin. No HTTP call and no extra API token.
 */
class RouteExecutor
{
    private const MAX_PAGE_SIZE = 100;

    public function __construct(
        private readonly ObjectManagerInterface $objectManager,
        private readonly ServiceInputProcessor $inputProcessor,
        private readonly ServiceOutputProcessor $outputProcessor,
        private readonly RouteCatalog $catalog,
        private readonly ParamsOverrider $paramsOverrider,
        private readonly GenericOutput $genericOutput
    ) {
    }

    /**
     * Magento's REST controller writes the id from a PUT path into the body. Without it a body that leaves the id out
     * would fail or create a second record.
     */
    public function body(array $route, array $pathParams, array $body): array
    {
        return $route['method'] === 'PUT'
            ? $this->paramsOverrider->overrideRequestBodyIdWithPathParam($pathParams, $body, $route['class'], $route['service_method'])
            : $body;
    }

    /**
     * @param array<string, string> $pathParams
     * @param array<string, mixed> $input query (GET) or body (POST/PUT) keyed by service method parameter names
     */
    /**
     * Parses the input exactly as execute() would, without calling the service: catches unknown fields and
     * type errors when a change is proposed instead of when an admin approves it.
     *
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function validate(array $route, array $pathParams, array $input): void
    {
        $this->inputProcessor->process($route['class'], $route['service_method'], $pathParams + $this->body($route, $pathParams, $input));
    }

    public function execute(array $route, array $pathParams, array $input): mixed
    {
        $input = $pathParams + $this->body($route, $pathParams, $input);
        foreach ($this->catalog->parameters($route) as $param) {
            if ($param['name'] === 'searchCriteria') {
                $size = (int)($input['searchCriteria']['pageSize'] ?? $input['searchCriteria']['page_size'] ?? 20);
                $input['searchCriteria']['pageSize'] = max(1, min(self::MAX_PAGE_SIZE, $size));
                unset($input['searchCriteria']['page_size']);
                $input['searchCriteria']['currentPage'] = max(1, (int)($input['searchCriteria']['currentPage'] ?? 1));
            }
        }
        $args = $this->inputProcessor->process($route['class'], $route['service_method'], $input);
        $service = $this->objectManager->get($route['class']);
        $result = $service->{$route['service_method']}(...array_values($args));
        return $this->genericOutput->fill($result, $this->outputProcessor->process($result, $route['class'], $route['service_method']));
    }
}
