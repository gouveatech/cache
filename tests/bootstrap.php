<?php

declare(strict_types=1);

$vendorAutoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
} else {
    require_once __DIR__ . '/Support/PsrStubs.php';
}
if (!interface_exists(\GouveaTech\Core\Provider\ServiceProvider::class)) {
    require_once dirname(__DIR__) . '/phpstan/stubs/core.php';
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'GouveaTech\\Cache\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $path = dirname(__DIR__) . '/src/' . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
    if (is_file($path)) {
        require $path;
    }
});

spl_autoload_register(static function (string $class): void {
    $prefix = 'GouveaTech\\Cache\\Tests\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $path = __DIR__ . '/' . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
    if (is_file($path)) {
        require $path;
    }
});
