<?php

declare(strict_types=1);

namespace Larapix\Core\Database;

interface SeederInterface
{
    public function run(): void;
}
