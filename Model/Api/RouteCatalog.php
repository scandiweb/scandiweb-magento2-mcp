<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Api;

use Magento\Framework\Api\SimpleDataObjectConverter;
use Magento\Framework\Reflection\MethodsMap;
use Magento\Webapi\Model\Config as WebapiConfig;

/**
 * Every REST route of every installed module (core, third-party, custom), read from Magento's merged webapi.xml.
 */
class RouteCatalog
{
    /** @var array<int, array<string, mixed>>|null */
    private ?array $routes = null;

    public function __construct(
        private readonly WebapiConfig $webapiConfig,
        private readonly MethodsMap $methodsMap
    ) {
    }

    /**
     * @return array<int, array{method: string, url: string, class: string, service_method: string, resources: string[]}>
     */
    public function all(): array
    {
        if ($this->routes === null) {
            $this->routes = [];
            foreach ($this->webapiConfig->getServices()['routes'] ?? [] as $url => $methods) {
                foreach ($methods as $httpMethod => $route) {
                    $this->routes[] = [
                        'method' => strtoupper((string)$httpMethod),
                        'url' => (string)$url,
                        'class' => (string)$route['service']['class'],
                        'service_method' => (string)$route['service']['method'],
                        'resources' => array_keys((array)($route['resources'] ?? [])),
                        'forced' => array_keys((array)($route['parameters'] ?? [])),
                    ];
                }
            }
        }
        return $this->routes;
    }

    /**
     * Matches a concrete path like /V1/products/ABC-1 to the route /V1/products/:sku.
     *
     * @return array{route: array<string, mixed>, path_params: array<string, string>}|null
     */
    public function match(string $method, string $path): ?array
    {
        $method = strtoupper($method);
        $parts = explode('/', trim($path, '/'));
        $best = null;
        $bestLiterals = -1;
        foreach ($this->all() as $route) {
            if ($route['method'] !== $method) {
                continue;
            }
            $template = explode('/', trim($route['url'], '/'));
            if (count($template) !== count($parts)) {
                continue;
            }
            $params = [];
            $literals = 0;
            foreach ($template as $i => $segment) {
                if (str_starts_with($segment, ':')) {
                    if ($parts[$i] === '') {
                        continue 2;
                    }
                    $params[substr($segment, 1)] = rawurldecode($parts[$i]);
                } elseif ($segment === $parts[$i]) {
                    $literals++;
                } else {
                    continue 2;
                }
            }
            if ($literals > $bestLiterals) {
                $best = ['route' => $route, 'path_params' => $params];
                $bestLiterals = $literals;
            }
        }
        return $best;
    }

    /**
     * @return array<int, array{name: string, type: string, required: bool}>
     */
    public function parameters(array $route): array
    {
        $out = [];
        foreach ((array)$this->methodsMap->getMethodParams($route['class'], $route['service_method']) as $param) {
            $type = (string)$param[MethodsMap::METHOD_META_TYPE];
            $item = [
                'name' => (string)$param[MethodsMap::METHOD_META_NAME],
                'type' => $type,
                'required' => !$param[MethodsMap::METHOD_META_HAS_DEFAULT_VALUE],
            ];
            if ($fields = $this->dataFields($type)) {
                $item['fields'] = $fields;
            }
            $out[] = $item;
        }
        return $out;
    }

    /** What the service method returns, without the leading backslash ("" when it is not declared). */
    public function returnType(array $route): string
    {
        try {
            return ltrim((string)$this->methodsMap->getMethodReturnType($route['class'], $route['service_method']), '\\');
        } catch (\Exception) {
            return '';
        }
    }

    /** @return array<string, string> field => type of a data interface; empty for anything else */
    public function fields(string $type): array
    {
        return $this->dataFields($type);
    }

    /**
     * JSON keys of a data interface (one level), so the AI does not guess them ("qty" vs "quantity").
     *
     * @return array<string, string> key => type
     */
    private function dataFields(string $type): array
    {
        $type = rtrim($type, '[]');
        if (!str_contains($type, '\\Data\\') || !interface_exists($type)) {
            return [];
        }
        $fields = [];
        try {
            foreach ($this->methodsMap->getMethodsMap($type) as $method => $meta) {
                if ($method === 'getExtensionAttributes' || !preg_match('/^(get|is)(.+)$/', $method, $m)) {
                    continue;
                }
                $fields[SimpleDataObjectConverter::camelCaseToSnakeCase($m[2])] = (string)($meta['type'] ?? '');
            }
        } catch (\Exception) {
            return [];
        }
        return $fields;
    }
}
