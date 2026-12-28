<?php

declare(strict_types=1);

namespace Larapix\Core\Application;

use Dotenv\Dotenv;
use Dotenv\Repository\Adapter\PutenvAdapter;
use Dotenv\Repository\RepositoryBuilder;

final class EnvLoader
{
    public function load(string $basePath, string $fileName = '.env'): bool
    {
        $filePath = rtrim($basePath, '/') . '/' . $fileName;

        if (! is_file($filePath) || ! is_readable($filePath)) {
            return false;
        }

        // Some SAPIs expose deployment variables only through getenv(). Read them
        // when checking precedence without writing to the process environment.
        $repository = RepositoryBuilder::createWithDefaultAdapters()
            ->addReader(PutenvAdapter::class)
            ->immutable()
            ->make();

        Dotenv::create($repository, $basePath, $fileName)->safeLoad();

        return true;
    }
}
