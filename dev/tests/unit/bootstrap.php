<?php
/**
 * Bootstrap for running the modules' unit tests straight from this repository,
 * without installing them into a Magento project.
 *
 * Point MAGENTO_VENDOR at the vendor directory of any Magento 2.4.4+ install; it
 * supplies the framework classes and PHPUnit. Nothing in that install is modified.
 *
 *   MAGENTO_VENDOR=/path/to/magento/vendor /path/to/magento/vendor/bin/phpunit
 *
 * Inside a Magento project use Magento's own harness instead (see the README).
 */

declare(strict_types=1);

$vendor = getenv('MAGENTO_VENDOR');
if (!$vendor || !is_file($vendor . '/autoload.php')) {
    fwrite(STDERR, "Set MAGENTO_VENDOR to a Magento vendor directory (the one containing autoload.php).\n");
    exit(1);
}
require $vendor . '/autoload.php';

$modules = [
    'Scandiweb\\Mcp\\'        => dirname(__DIR__, 3) . '/Scandiweb/Mcp/',
    'Scandiweb\\McpContent\\' => dirname(__DIR__, 3) . '/Scandiweb/McpContent/',
];

spl_autoload_register(static function (string $class) use ($modules): void {
    foreach ($modules as $prefix => $directory) {
        if (str_starts_with($class, $prefix)) {
            $file = $directory . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }

            return;
        }
    }

    // Magento generates *Factory classes at runtime; tests only need something to mock.
    $subject = substr($class, 0, -7);
    if (str_ends_with($class, 'Factory') && (class_exists($subject) || interface_exists($subject))) {
        $separator = strrpos($class, '\\');
        eval(sprintf(
            'namespace %s; class %s { public function create(array $data = []) {} }',
            substr($class, 0, (int)$separator),
            substr($class, (int)$separator + 1)
        ));
    }
});
