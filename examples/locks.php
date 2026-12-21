<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use GouveaTech\Cache\Lock\ArrayLockBackend;
use GouveaTech\Cache\Lock\LockManager;

$lease = (new LockManager(new ArrayLockBackend()))->tryAcquire('example:single-process', 10);
if ($lease === null) {
    fwrite(STDOUT, "Lock is already held.\n");
    exit(1);
}

try {
    fwrite(STDOUT, "Lock acquired for this PHP process.\n");
} finally {
    $lease->release();
}
