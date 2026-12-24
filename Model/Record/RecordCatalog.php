<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);
namespace Scandiweb\Mcp\Model\Record;

use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Component\ComponentRegistrarInterface;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Framework\ObjectManager\ConfigInterface as ObjectManagerConfig;
use Scandiweb\Mcp\Model\Api\RouteCatalog;

/**
 * Records of installed modules that have a repository class but no REST route. Those with one belong to api_get.
 */
class RecordCatalog
{
    /** @var array<string, array>|null */
    private ?array $types = null;

    public function __construct(
        private readonly ComponentRegistrarInterface $registrar,
        private readonly ModuleListInterface $modules,
        private readonly ObjectManagerConfig $objectManagerConfig,
        private readonly RouteCatalog $routes
    ) {
    }

    /** @return array<string, array{name: string, module: string, class: string, entity: string, reader: string, search: bool, save: bool, delete: bool}> */
    public function all(): array
    {
        if ($this->types !== null) {
            return $this->types;
        }
        $withRoute = array_fill_keys(array_column($this->routes->all(), 'class'), true);
        $this->types = [];
        foreach (array_keys($this->modules->getAll()) as $module) {
            $dir = $this->registrar->getPath(ComponentRegistrar::MODULE, $module) . '/Api';
            foreach (is_dir($dir) ? $this->files($dir) : [] as $file) {
                $type = $this->describe($file, substr($file, strlen($dir) + 1), $module);
                if ($type && !isset($withRoute[$type['class']])) {
                    $this->types[$type['name']] = $type;
                }
            }
        }
        ksort($this->types);
        return $this->types;
    }

    public function get(string $name): ?array
    {
        return $this->all()[$name] ?? null;
    }

    /** @return string[] */
    private function files(string $dir): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_ends_with($file->getFilename(), 'RepositoryInterface.php')) {
                $files[] = $file->getPathname();
            }
        }
        return $files;
    }

    private function describe(string $file, string $path, string $module): ?array
    {
        if (!preg_match('/^namespace\s+([\w\\\\]+)\s*;/m', (string)file_get_contents($file), $m)) {
            return null;
        }
        $class = $m[1] . '\\' . basename($file, '.php');
        try {
            if (!interface_exists($class) || ltrim($this->objectManagerConfig->getPreference($class), '\\') === $class) {
                return null;
            }
            return self::fromInterface(new \ReflectionClass($class), $module . '/' . rtrim(substr($path, 0, -strlen('RepositoryInterface.php')), '/'), $module);
        } catch (\Throwable) {
            // e.g. it extends a class of a module that is not installed
            return null;
        }
    }

    public static function fromInterface(\ReflectionClass $class, string $name, string $module): ?array
    {
        $reader = null;
        foreach (['getById', 'get'] as $method) {
            if ($class->hasMethod($method) && $class->getMethod($method)->getNumberOfRequiredParameters() === 1
                && self::classOf($class->getMethod($method)->getParameters()[0]) === null) {
                $reader = $method;
                break;
            }
        }
        $entity = $class->hasMethod('save') && $class->getMethod('save')->getNumberOfRequiredParameters() === 1
            ? self::classOf($class->getMethod('save')->getParameters()[0]) : null;
        if ($reader === null || $entity === null) {
            return null;
        }
        return [
            'name' => $name,
            'module' => $module,
            'class' => $class->getName(),
            'entity' => $entity,
            'reader' => $reader,
            'search' => $class->hasMethod('getList') && $class->getMethod('getList')->getNumberOfRequiredParameters() === 1
                && self::classOf($class->getMethod('getList')->getParameters()[0]) === \Magento\Framework\Api\SearchCriteriaInterface::class,
            'save' => true,
            'delete' => $class->hasMethod('delete') && $class->getMethod('delete')->getNumberOfRequiredParameters() === 1
                && self::classOf($class->getMethod('delete')->getParameters()[0]) === $entity,
        ];
    }

    private static function classOf(\ReflectionParameter $parameter): ?string
    {
        $type = $parameter->getType();
        return $type instanceof \ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null;
    }
}
