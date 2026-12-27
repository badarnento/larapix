<?php

declare(strict_types=1);

namespace Larapi\Extensions\Queue;

interface JobInterface
{
    public function handle(): void;
}
