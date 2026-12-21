<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Exception;

use InvalidArgumentException;
use Psr\Cache\InvalidArgumentException as Psr6InvalidArgumentException;
use Psr\SimpleCache\InvalidArgumentException as Psr16InvalidArgumentException;

final class InvalidCacheKeyException extends InvalidArgumentException implements Psr6InvalidArgumentException, Psr16InvalidArgumentException
{
}
