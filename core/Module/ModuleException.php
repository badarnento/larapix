<?php

declare(strict_types=1);

namespace Larapix\Core\Module;

use RuntimeException;

final class ModuleException extends RuntimeException
{
    public static function invalidManifest(string $path, string $reason): self
    {
        return new self(sprintf('Invalid module manifest at "%s": %s', $path, $reason));
    }

    public static function duplicateModule(string $name): self
    {
        return new self(sprintf('Duplicate module registration detected for "%s".', $name));
    }

    public static function missingDependency(string $module, string $dependency): self
    {
        return new self(sprintf(
            'Module "%s" depends on "%s", which is not registered or active in this runtime.',
            $module,
            $dependency,
        ));
    }

    public static function disabledDependency(string $module, string $dependency): self
    {
        return new self(sprintf(
            'Module "%s" depends on "%s", which is currently disabled.',
            $module,
            $dependency,
        ));
    }

    /**
     * @param  list<string>  $chain
     */
    public static function circularDependency(array $chain): self
    {
        return new self(sprintf(
            'Circular module dependency detected: %s.',
            implode(' -> ', $chain),
        ));
    }
}
