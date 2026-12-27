<?php

declare(strict_types=1);

namespace Larapix\Core\Application;

use Dotenv\Dotenv;

final class EnvLoader
{
    public function load(string $basePath, string $fileName = '.env'): bool
    {
        $filePath = rtrim($basePath, '/') . '/' . $fileName;

        if (! is_file($filePath) || ! is_readable($filePath)) {
            return false;
        }

        Dotenv::createImmutable($basePath, $fileName)->safeLoad();

        return true;
    }
}
