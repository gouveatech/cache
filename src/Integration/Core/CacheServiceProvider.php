<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Integration\Core;

use Closure;
use GouveaTech\Cache\CachePool;
use GouveaTech\Cache\Psr16Cache;
use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Container\Lifetime;
use GouveaTech\Core\Provider\ServiceProvider;
use LogicException;

/** Optional Core bridge. The caller supplies a pool factory so storage and tenant scope stay explicit. */
final class CacheServiceProvider implements ServiceProvider
{
    /** @var Closure(Container): CachePool */
    private readonly Closure $poolFactory;

    /** @param callable(Container): CachePool $poolFactory */
    public function __construct(callable $poolFactory)
    {
        $this->poolFactory = Closure::fromCallable($poolFactory);
    }

    public function id(): string
    {
        return 'gouveatech.cache';
    }

    /** @return list<string> */
    public function dependencies(): array
    {
        return [];
    }

    public function register(Container $container, ConfigRepository $configuration): void
    {
        $factory = $this->poolFactory;
        $container->factory(CachePool::class, static function (Container $container, array $parameters = []) use ($factory): CachePool {
            return $factory($container);
        }, Lifetime::SCOPED);
        $container->factory(Psr16Cache::class, static function (Container $container, array $parameters = []): Psr16Cache {
            $pool = $container->get(CachePool::class);
            if (!$pool instanceof CachePool) {
                throw new LogicException('The scoped Core cache binding is invalid.');
            }

            return new Psr16Cache($pool);
        }, Lifetime::SCOPED);
    }

    public function boot(Application $application): void
    {
    }

    public function shutdown(Application $application): void
    {
    }
}
