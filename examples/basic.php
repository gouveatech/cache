<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use GouveaTech\Cache\CachePool;
use GouveaTech\Cache\Codec\SafeValueCodec;
use GouveaTech\Cache\Psr16Cache;
use GouveaTech\Cache\Store\ArrayStore;

$cache = new Psr16Cache(new CachePool(new ArrayStore(), new SafeValueCodec()));
$cache->set('demo.message', 'cache is ready', 30);
fwrite(STDOUT, (string) $cache->get('demo.message') . PHP_EOL);
