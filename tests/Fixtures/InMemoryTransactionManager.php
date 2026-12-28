<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Closure;
use Larapix\Core\Contracts\TransactionManagerInterface;

final class InMemoryTransactionManager implements TransactionManagerInterface
{
    public function runInTransaction(Closure $callback): mixed
    {
        return $callback();
    }
}
