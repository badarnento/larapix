<?php

declare(strict_types=1);

namespace Larapix\Core\Runtime;

use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Contracts\ApplicationInterface;
use Larapix\Core\Http\HttpKernel;
use Larapix\Core\Http\ResponseEmitter;

final class RuntimeManager
{
    public function createHttpRuntime(
        ApplicationInterface $app,
        ?string $forceDriver = null,
    ): HttpRuntimeInterface {
        $config = $app->config();
        $driver = $forceDriver ?? $config->string('runtime.http.driver', 'builtin');

        $kernel = $app->container()->make(HttpKernel::class);
        $emitter = $app->container()->make(ResponseEmitter::class);

        return match ($driver) {
            'builtin' => new SingleRequestRuntime($kernel, $emitter, 'builtin'),
            'fpm' => new SingleRequestRuntime($kernel, $emitter, 'fpm'),
            'frankenphp' => new FrankenPhpWorkerRuntime(
                kernel: $kernel,
                emitter: $emitter,
                maxRequests: $config->int('runtime.frankenphp.max_requests', 1000),
            ),
            default => throw new ConfigurationException(sprintf(
                'Unsupported HTTP runtime driver "%s". Expected one of: builtin, frankenphp, fpm.',
                $driver,
            )),
        };
    }

    /**
     * Builds the PHP built-in development server command line.
     *
     * @return list<string>
     */
    public static function builtInServerCommand(
        string $basePath,
        string $host = '127.0.0.1',
        int $port = 8400,
        string $phpBinary = PHP_BINARY,
    ): array {
        return [
            $phpBinary,
            '-S',
            sprintf('%s:%d', $host, $port),
            '-t',
            rtrim($basePath, '/') . '/public',
            __DIR__ . '/router.php',
        ];
    }
}
