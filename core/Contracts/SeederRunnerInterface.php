<?php

declare(strict_types=1);

namespace Larapi\Core\Contracts;

interface SeederRunnerInterface
{
    /**
     * @param  class-string  $seederClass
     */
    public function run(string $seederClass): void;
}
