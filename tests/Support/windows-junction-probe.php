<?php

declare(strict_types=1);

require __DIR__ . '/../bootstrap.php';

$junction = getenv('GT_CACHE_TEST_JUNCTION');
if (!is_string($junction) || $junction === '') {
    exit(2);
}

try {
    new \GouveaTech\Cache\Store\FileStore($junction);
} catch (\GouveaTech\Cache\Exception\CacheException) {
    exit(0);
}

exit(1);
