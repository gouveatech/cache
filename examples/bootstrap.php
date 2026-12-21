<?php

declare(strict_types=1);

$packageRoot = dirname(__DIR__);
$packageAutoload = $packageRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
if (is_file($packageAutoload)) {
    require_once $packageAutoload;
    return;
}

$localTestBootstrap = $packageRoot . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'bootstrap.php';
if (is_file($localTestBootstrap)) {
    require_once $localTestBootstrap;
    return;
}

$directory = dirname($packageRoot);
for ($level = 0; $level < 8; ++$level) {
    $autoload = $directory . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
    if (is_file($autoload)) {
        require_once $autoload;
        return;
    }
    $parent = dirname($directory);
    if ($parent === $directory) {
        break;
    }
    $directory = $parent;
}

throw new RuntimeException('Composer autoload.php was not found. Install the package in a Composer consumer first.');
