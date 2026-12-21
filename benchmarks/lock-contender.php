<?php

declare(strict_types=1);

$vendorAutoload = dirname(__DIR__) . '/vendor/autoload.php';
require is_file($vendorAutoload) ? $vendorAutoload : dirname(__DIR__) . '/tests/bootstrap.php';

use GouveaTech\Cache\Lock\FileLockBackend;
use GouveaTech\Cache\Lock\LockManager;

$arguments = $GLOBALS['argv'] ?? null;
if (!is_array($arguments) || !is_string($arguments[1] ?? null) || !is_string($arguments[2] ?? null)) {
    exit(2);
}
$directory = $arguments[1];
$iterations = filter_var($arguments[2], FILTER_VALIDATE_INT);
if (!is_int($iterations) || $iterations < 1) {
    exit(2);
}
$manager = new LockManager(new FileLockBackend($directory), maxWaitSeconds: 2.0);
for ($index = 0; $index < $iterations; ++$index) {
    $lease = $manager->acquire('benchmark:shared', 2.0, 5);
    if ($lease === null || !$lease->release()) {
        exit(3);
    }
}
fwrite(STDOUT, (string) $iterations . PHP_EOL);
