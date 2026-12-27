<?php

declare(strict_types=1);

namespace Larapi\Core\Application;

use Larapi\Core\Contracts\ConfigInterface;

final class RuntimeConfigValidator
{
    /** @var list<string> */
    private const VALID_HTTP_DRIVERS = ['builtin', 'frankenphp', 'fpm'];

    /** @var list<string> */
    private const VALID_FRANKENPHP_MODES = ['classic', 'worker'];

    public function validate(ConfigInterface $config): void
    {
        if (! $config->has('runtime')) {
            return;
        }

        $driver = $config->string('runtime.http.driver', 'builtin');

        if (! in_array($driver, self::VALID_HTTP_DRIVERS, true)) {
            throw new ConfigurationException(sprintf(
                'Invalid HTTP runtime driver "%s". Expected one of: %s.',
                $driver,
                implode(', ', self::VALID_HTTP_DRIVERS),
            ));
        }

        $port = $config->int('runtime.http.port', 8000);

        if ($port < 1 || $port > 65535) {
            throw new ConfigurationException(sprintf(
                'Invalid HTTP port %d. Port must be between 1 and 65535.',
                $port,
            ));
        }

        $mode = $config->string('runtime.frankenphp.mode', 'classic');

        if (! in_array($mode, self::VALID_FRANKENPHP_MODES, true)) {
            throw new ConfigurationException(sprintf(
                'Invalid FrankenPHP mode "%s". Expected one of: %s.',
                $mode,
                implode(', ', self::VALID_FRANKENPHP_MODES),
            ));
        }

        $workers = $config->int('runtime.frankenphp.worker_count', 4);

        if ($workers < 1) {
            throw new ConfigurationException(sprintf(
                'Invalid FrankenPHP worker count %d. Must be at least 1.',
                $workers,
            ));
        }

        $maxRequests = $config->int('runtime.frankenphp.max_requests', 1000);

        if ($maxRequests < 0) {
            throw new ConfigurationException(sprintf(
                'Invalid FrankenPHP max_requests %d. Must be 0 (unlimited) or a positive integer.',
                $maxRequests,
            ));
        }
    }
}
