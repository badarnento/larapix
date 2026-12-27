<?php

declare(strict_types=1);

namespace Larapix\Core\Contracts;

interface SeederRunnerInterface
{
    /**
     * @param  class-string  $seederClass
     */
    public function run(string $seederClass): void;
}
