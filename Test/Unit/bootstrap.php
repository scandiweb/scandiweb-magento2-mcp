<?php
declare(strict_types=1);

$root = getenv('MAGENTO_ROOT') ?: dirname(__DIR__, 6);
require $root . '/dev/tests/unit/framework/bootstrap.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'Scandiweb\\Mcp\\';
    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__, 2) . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
