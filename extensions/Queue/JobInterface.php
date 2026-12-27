<?php

declare(strict_types=1);

namespace Larapix\Extensions\Queue;

interface JobInterface
{
    public function handle(): void;
}
