<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Grid;

use Magento\Backend\App\AbstractAction;
use Magento\Backend\Model\Menu;
use Magento\Backend\Model\Menu\Config as MenuConfig;
use Magento\Framework\App\Route\ConfigInterface as RouteConfig;
use Magento\Framework\App\Router\ActionList;
use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Component\ComponentRegistrarInterface;
use Magento\Framework\Module\ModuleListInterface;

/**
 * Every UI-component grid of the enabled modules, with its declared permission and the admin pages it stands on.
 * Create it inside AdminContext: the menu and the admin routes exist only there.
 */
class GridCatalog
{
    private const DEFAULT_RESOURCE = 'Magento_Backend::admin';

    public function __construct(
        private readonly ComponentRegistrarInterface $registrar,
        private readonly ModuleListInterface $modules,
        private readonly MenuConfig $menuConfig,
        private readonly RouteConfig $routeConfig,
        private readonly ActionList $actions
    ) {
    }

    /** @return array<string, array{name: string, modules: string[], provider_module: string, providers: string[], acl: string[], pages: array}> */
    public function all(): array
    {
        $grids = [];
        $handles = [];
        foreach (array_keys($this->modules->getAll()) as $module) {
            $dir = $this->registrar->getPath(ComponentRegistrar::MODULE, $module);
            foreach (['adminhtml', 'base'] as $area) {
                foreach (glob($dir . '/view/' . $area . '/ui_component/*.xml') ?: [] as $file) {
                    $this->readGrid($file, $module, $grids);
                }
                foreach (glob($dir . '/view/' . $area . '/layout/*.xml') ?: [] as $file) {
                    if (preg_match_all('/<uiComponent[^>]*\sname="([^"]+)"/', (string)file_get_contents($file), $m)) {
                        foreach ($m[1] as $name) {
                            $handles[$name][basename($file, '.xml')] = true;
                        }
                    }
                }
            }
        }
        // Without a data source a file only extends a grid of another module that is not installed.
        $grids = array_filter($grids, static fn(array $g): bool => $g['provider_module'] !== '');
        $menu = $this->menuPages();
        foreach ($grids as $name => &$grid) {
            foreach (array_keys($handles[$name] ?? []) as $handle) {
                $grid['pages'][] = $this->page((string)$handle, $menu);
            }
        }
        unset($grid);
        ksort($grids);
        return $grids;
    }

    private function readGrid(string $file, string $module, array &$grids): void
    {
        $content = (string)file_get_contents($file);
        if (!str_contains($content, '<listing')) {
            return;
        }
        $xml = simplexml_load_string($content);
        if ($xml === false || $xml->getName() !== 'listing') {
            return;
        }
        $name = basename($file, '.xml');
        $grids[$name] ??= ['name' => $name, 'modules' => [], 'provider_module' => '', 'providers' => [], 'acl' => [], 'pages' => []];
        $grids[$name]['modules'][] = $module;
        foreach ($xml->xpath('dataSource') ?: [] as $source) {
            $class = (string)($source->dataProvider['class'] ?? '');
            foreach ($source->xpath('.//argument[@name="class"]') ?: [] as $argument) {
                $class = $class ?: trim((string)$argument);
            }
            if ($class !== '') {
                $grids[$name]['provider_module'] = $grids[$name]['provider_module'] ?: $module;
                $grids[$name]['providers'][] = $class;
            }
            foreach ($source->xpath('aclResource | .//item[@name="aclResource"]') ?: [] as $acl) {
                $grids[$name]['acl'][] = trim((string)$acl);
            }
        }
        $grids[$name]['acl'] = array_values(array_unique(array_filter($grids[$name]['acl'])));
    }

    /** @return array{title: string, resources: string[]} */
    private function page(string $handle, array $menu): array
    {
        $resources = [];
        foreach ($menu[$handle]['resources'] ?? [] as $resource) {
            $resources[] = $resource;
        }
        if ($resource = $this->controllerResource($handle)) {
            $resources[] = $resource;
        }
        return ['title' => $menu[$handle]['title'] ?? '', 'resources' => array_values(array_unique($resources))];
    }

    private function controllerResource(string $handle): ?string
    {
        $parts = explode('_', $handle);
        $action = array_pop($parts);
        for ($i = count($parts) - 1; $i > 0; $i--) {
            $frontName = $this->routeConfig->getRouteFrontName(implode('_', array_slice($parts, 0, $i)), 'adminhtml');
            foreach ($this->routeConfig->getModulesByFrontName((string)$frontName, 'adminhtml') as $module) {
                // The module list names some admin controllers with their area: Magento_Catalog_Adminhtml.
                $module = preg_replace('/_Adminhtml$/', '', (string)$module);
                $class = $this->actions->get($module, 'adminhtml', implode('_', array_slice($parts, $i)), $action);
                if ($class && is_subclass_of($class, AbstractAction::class) && $class::ADMIN_RESOURCE !== self::DEFAULT_RESOURCE) {
                    return $class::ADMIN_RESOURCE;
                }
            }
        }
        return null;
    }

    /** @return array<string, array{title: string, resources: string[]}> layout handle => menu entry */
    private function menuPages(): array
    {
        $pages = [];
        $this->walk($this->menuConfig->getMenu(), [], $pages);
        return $pages;
    }

    private function walk(Menu $menu, array $path, array &$pages): void
    {
        foreach ($menu as $item) {
            $title = array_merge($path, [(string)$item->getTitle()]);
            if ($action = (string)$item->getAction()) {
                $parts = array_pad(array_slice(explode('/', trim($action, '/')), 0, 3), 3, 'index');
                $route = (string)($this->routeConfig->getRouteByFrontName($parts[0], 'adminhtml') ?: $parts[0]);
                $data = $item->toArray();
                $handle = strtolower($route . '_' . $parts[1] . '_' . $parts[2]);
                $pages[$handle] ??= ['title' => implode(' > ', $title), 'resources' => array_filter([(string)($data['resource'] ?? '')])];
            }
            if ($item->hasChildren()) {
                $this->walk($item->getChildren(), $title, $pages);
            }
        }
    }
}
