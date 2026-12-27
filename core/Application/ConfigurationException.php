<?php

declare(strict_types=1);

namespace Larapix\Core\Application;

use RuntimeException;

final class ConfigurationException extends RuntimeException
{
    public static function invalidType(string $key, string $expected, mixed $actual): self
    {
        return new self(sprintf(
            'Configuration key "%s" must be of type %s, %s given.',
            $key,
            $expected,
            get_debug_type($actual),
        ));
    }

    public static function missingKey(string $key): self
    {
        return new self(sprintf('Required configuration key "%s" is missing.', $key));
    }

    public static function invalidFile(string $path): self
    {
        return new self(sprintf('Configuration file "%s" must return an array.', $path));
    }
}
