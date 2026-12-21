<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Exception;

use Psr\Cache\CacheException as Psr6CacheException;
use Psr\SimpleCache\CacheException as Psr16CacheException;
use RuntimeException;

final class CacheException extends RuntimeException implements Psr6CacheException, Psr16CacheException
{
}
