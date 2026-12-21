# Benchmarks

`run.php` is a reproducible microbenchmark for the in-memory pool and lock backend. It prints the PHP version, operating system, iteration count, elapsed wall time, operations per second, and peak allocated memory. It measures local PHP work only; network, Redis, and database latency are deliberately excluded.

Run:

```sh
composer benchmark
```

Use the same PHP build, CPU power mode, and iteration count when comparing runs. The script warms each case once, uses `hrtime()`, and reports measured values rather than estimates. It does not compare against Symfony, Laravel, or another cache package.
