<?php

declare(strict_types=1);

$vendorAutoload = dirname(__DIR__) . '/vendor/autoload.php';
require is_file($vendorAutoload) ? $vendorAutoload : dirname(__DIR__) . '/tests/bootstrap.php';

use GouveaTech\Cache\CachePool;
use GouveaTech\Cache\Codec\SafeValueCodec;
use GouveaTech\Cache\Lock\ArrayLockBackend;
use GouveaTech\Cache\Lock\LockManager;
use GouveaTech\Cache\Psr16Cache;
use GouveaTech\Cache\Store\ArrayStore;

$iterations = 100_000;
$cache = new Psr16Cache(new CachePool(new ArrayStore(), new SafeValueCodec()));
$cache->set('bench.hit', ['id' => 1, 'flag' => true]);
$lockManager = new LockManager(new ArrayLockBackend());

/** @param callable(): void $operation */
$measure = static function (string $name, callable $operation, int $count): void {
    $operation();
    $start = hrtime(true);
    for ($index = 0; $index < $count; ++$index) {
        $operation();
    }
    $seconds = (hrtime(true) - $start) / 1_000_000_000;
    fwrite(STDOUT, json_encode([
        'case' => $name,
        'iterations' => $count,
        'seconds' => round($seconds, 6),
        'ops_per_second' => (int) round($count / max($seconds, 0.000001)),
        'peak_memory_bytes' => memory_get_peak_usage(true),
    ], JSON_THROW_ON_ERROR) . PHP_EOL);
};

fwrite(STDOUT, json_encode([
    'php' => PHP_VERSION,
    'os' => PHP_OS_FAMILY,
    'iterations' => $iterations,
], JSON_THROW_ON_ERROR) . PHP_EOL);

$measure('cache-hit', static function () use ($cache): void {
    $cache->get('bench.hit');
}, $iterations);
$measure('cache-miss', static function () use ($cache): void {
    $cache->get('bench.missing');
}, $iterations);
$measure('cache-write', static function () use ($cache): void {
    $cache->set('bench.write', ['counter' => 5]);
}, $iterations);
$measure('cache-multiple-read-10', static function () use ($cache): void {
    $cache->getMultiple(['bench.hit', 'bench.missing', 'bench.hit', 'bench.missing', 'bench.hit', 'bench.missing', 'bench.hit', 'bench.missing', 'bench.hit', 'bench.missing']);
}, intdiv($iterations, 10));
$measure('lock-acquire-release', static function () use ($lockManager): void {
    $lease = $lockManager->tryAcquire('benchmark');
    if ($lease === null) {
        throw new RuntimeException('Lock benchmark could not acquire its synthetic lock.');
    }
    $lease->release();
}, $iterations);

$concurrentRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-cache-benchmark-' . bin2hex(random_bytes(8));
if (!mkdir($concurrentRoot, 0700)) {
    throw new RuntimeException('Could not create isolated lock benchmark directory.');
}
$workerCount = 4;
$perWorker = 250;
$processes = [];
$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$workerPath = __DIR__ . '/lock-contender.php';
$started = hrtime(true);
for ($worker = 0; $worker < $workerCount; ++$worker) {
    $process = proc_open([PHP_BINARY, $workerPath, $concurrentRoot, (string) $perWorker], $descriptors, $pipes, dirname(__DIR__));
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start lock benchmark worker.');
    }
    fclose($pipes[0]);
    $processes[] = [$process, $pipes[1], $pipes[2]];
}
$successfulOperations = 0;
foreach ($processes as [$process, $stdout, $stderr]) {
    $reported = stream_get_contents($stdout);
    $failure = stream_get_contents($stderr);
    fclose($stdout);
    fclose($stderr);
    $exitCode = proc_close($process);
    if ($exitCode !== 0 || !is_string($reported) || trim($reported) !== (string) $perWorker) {
        throw new RuntimeException('Contended file-lock benchmark failed: ' . trim((string) $failure));
    }
    $successfulOperations += $perWorker;
}
$seconds = (hrtime(true) - $started) / 1_000_000_000;
fwrite(STDOUT, json_encode([
    'case' => 'file-lock-process-contention',
    'workers' => $workerCount,
    'iterations_per_worker' => $perWorker,
    'successful_operations' => $successfulOperations,
    'seconds' => round($seconds, 6),
    'ops_per_second' => (int) round($successfulOperations / max($seconds, 0.000001)),
    'peak_memory_bytes' => memory_get_peak_usage(true),
], JSON_THROW_ON_ERROR) . PHP_EOL);
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($concurrentRoot, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST,
);
foreach ($iterator as $entry) {
    if (!$entry instanceof SplFileInfo) {
        continue;
    }
    if ($entry->isDir() && !$entry->isLink()) {
        @rmdir($entry->getPathname());
    } else {
        @unlink($entry->getPathname());
    }
}
@rmdir($concurrentRoot);
