<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use GouveaTech\Cache\Lock\FileLockBackend;
use GouveaTech\Cache\Lock\LockManager;

$arguments = $GLOBALS['argv'] ?? null;
if (!is_array($arguments)) {
    exit(2);
}
[$script, $directory, $barrier, $waitMilliseconds] = $arguments + [null, null, null, null, null];
if (!is_string($directory) || !is_string($barrier) || !is_string($waitMilliseconds)) {
    exit(2);
}
$lease = (new LockManager(new FileLockBackend($directory)))->tryAcquire('shared-worker-test', 3);
if ($lease === null || file_put_contents($barrier, 'ready', LOCK_EX) === false) {
    exit(3);
}
usleep((int) $waitMilliseconds * 1_000);
$lease->release();
