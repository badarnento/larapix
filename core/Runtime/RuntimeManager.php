<?php

declare(strict_types=1);

namespace Larapi\Core\Runtime;

use Larapi\Core\Application\ConfigurationException;
use Larapi\Core\Contracts\ApplicationInterface;
use Larapi\Core\Http\HttpKernel;
use Larapi\Core\Http\ResponseEmitter;

final class RuntimeManager
{
    public function createHttpRuntime(
        ApplicationInterface $app,
        ?string $forceDriver = null,
        ?string $forceFrankenPhpMode = null,
    ): HttpRuntimeInterface {
        $config = $app->config();
        $driver = $forceDriver ?? $config->string('runtime.http.driver', 'builtin');

        $kernel = $app->container()->make(HttpKernel::class);
        $emitter = $app->container()->make(ResponseEmitter::class);

        return match ($driver) {
            'builtin' => new SingleRequestRuntime($kernel, $emitter, 'builtin'),
            'fpm' => new SingleRequestRuntime($kernel, $emitter, 'fpm'),
            'frankenphp' => $this->createFrankenPhpRuntime($app, $kernel, $emitter, $forceFrankenPhpMode),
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
        int $port = 8000,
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

    private function createFrankenPhpRuntime(
        ApplicationInterface $app,
        HttpKernel $kernel,
        ResponseEmitter $emitter,
        ?string $forceMode,
    ): HttpRuntimeInterface {
        $mode = $forceMode ?? $app->config()->string('runtime.frankenphp.mode', 'classic');

        return match ($mode) {
            'classic' => new SingleRequestRuntime($kernel, $emitter, 'frankenphp:classic'),
            'worker' => new FrankenPhpWorkerRuntime(
                kernel: $kernel,
                emitter: $emitter,
                maxRequests: $app->config()->int('runtime.frankenphp.max_requests', 1000),
            ),
            default => throw new ConfigurationException(sprintf(
                'Unsupported FrankenPHP mode "%s". Expected "classic" or "worker".',
                $mode,
            )),
        };
    }
}
