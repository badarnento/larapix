<?php

declare(strict_types=1);

namespace Larapi\Core\Database;

use InvalidArgumentException;
use Larapi\Core\Contracts\ContainerInterface;
use Larapi\Core\Contracts\SeederRunnerInterface;

final class SeederRunner implements SeederRunnerInterface
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {}

    /**
     * @param  class-string  $seederClass
     */
    public function run(string $seederClass): void
    {
        if (! is_subclass_of($seederClass, SeederInterface::class)) {
            throw new InvalidArgumentException(sprintf(
                'Seeder "%s" must implement %s.',
                $seederClass,
                SeederInterface::class,
            ));
        }

        $seeder = $this->container->make($seederClass);
        $seeder->run();
    }
}
