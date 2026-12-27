<?php

declare(strict_types=1);

namespace Larapix\Core\Extension;

use RuntimeException;

final class ExtensionException extends RuntimeException
{
    public static function duplicateExtension(string $name): self
    {
        return new self(sprintf('Duplicate extension registration detected for "%s".', $name));
    }

    public static function missingDependency(string $extension, string $dependency): self
    {
        return new self(sprintf(
            'Extension "%s" depends on extension "%s", which is not registered.',
            $extension,
            $dependency,
        ));
    }

    public static function disabledDependency(string $extension, string $dependency): self
    {
        return new self(sprintf(
            'Extension "%s" depends on extension "%s", which is currently disabled in config/features.php.',
            $extension,
            $dependency,
        ));
    }

    /**
     * @param  list<string>  $chain
     */
    public static function circularDependency(array $chain): self
    {
        return new self(sprintf(
            'Circular extension dependency detected: %s.',
            implode(' -> ', $chain),
        ));
    }

    public static function missingPackage(string $extension, string $symbol, string $package): self
    {
        return new self(sprintf(
            'Extension "%s" is enabled but requires "%s" (%s). Install it via "composer require %s" or disable "%s" in config/features.php.',
            $extension,
            $symbol,
            $package,
            $package,
            $extension,
        ));
    }
}
