<?php

declare(strict_types=1);

namespace GouveaTech\Core\Application {
    class Application
    {
    }
}

namespace GouveaTech\Core\Config {
    class ConfigRepository
    {
    }
}

namespace GouveaTech\Core\Container {
    use Closure;

    enum Lifetime: string
    {
        case TRANSIENT = 'transient';
        case SINGLETON = 'singleton';
        case SCOPED = 'scoped';
    }

    class Container
    {
        public function factory(string $id, Closure $factory, Lifetime $lifetime = Lifetime::TRANSIENT): self
        {
            return $this;
        }

        public function get(string $id): mixed
        {
            return null;
        }
    }
}

namespace GouveaTech\Core\Provider {
    use GouveaTech\Core\Application\Application;
    use GouveaTech\Core\Config\ConfigRepository;
    use GouveaTech\Core\Container\Container;

    interface ServiceProvider
    {
        public function id(): string;

        /** @return list<string> */
        public function dependencies(): array;

        public function register(Container $container, ConfigRepository $configuration): void;

        public function boot(Application $application): void;

        public function shutdown(Application $application): void;
    }
}
