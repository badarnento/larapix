<?php

declare(strict_types=1);

namespace Larapi\Core\Database;

interface SeederInterface
{
    public function run(): void;
}
