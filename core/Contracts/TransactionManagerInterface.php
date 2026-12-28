<?php

declare(strict_types=1);

namespace Larapix\Core\Contracts;

use Closure;

interface TransactionManagerInterface
{
    /**
     * Executes a callback inside an atomic transaction boundary.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function runInTransaction(Closure $callback): mixed;
}
