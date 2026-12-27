<?php

declare(strict_types=1);

namespace Larapix\Core\Services;

use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Http\RequestContext;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\NullHandler;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Psr\Log\LoggerInterface;

final class LoggerFactory
{
    public function __construct(
        private readonly ConfigInterface $config,
        private readonly RequestContext $context,
        private readonly string $logsPath,
    ) {}

    public function create(?string $channel = null): LoggerInterface
    {
        $channelName = $channel ?? $this->config->string('logging.default', 'stack');
        $loggerName = $this->config->string('app.name', 'larapix');

        $handlers = $this->resolveHandlers($channelName);

        /** @var list<string> $redactedKeys */
        $redactedKeys = array_values(array_filter(
            $this->config->array('logging.redacted_keys', []),
            static fn(mixed $item): bool => is_string($item),
        ));

        return new Logger(
            name: $loggerName,
            handlers: $handlers,
            processors: [
                new RequestContextProcessor($this->context),
                new SensitiveDataRedactor($redactedKeys),
            ],
        );
    }

    /**
     * @param  array<string, true>  $visited
     * @return list<HandlerInterface>
     */
    private function resolveHandlers(string $channelName, array $visited = []): array
    {
        if (isset($visited[$channelName])) {
            throw new ConfigurationException(sprintf(
                'Circular logging stack configuration detected for channel "%s".',
                $channelName,
            ));
        }

        $visited[$channelName] = true;

        $channels = $this->config->array('logging.channels', []);
        $channelConfig = $channels[$channelName] ?? null;

        if (! is_array($channelConfig)) {
            if ($channelName === 'null') {
                return [new NullHandler()];
            }

            throw new ConfigurationException(sprintf(
                'Log channel "%s" is not configured in config/logging.php.',
                $channelName,
            ));
        }

        $driver = is_string($channelConfig['driver'] ?? null) ? $channelConfig['driver'] : '';

        return match ($driver) {
            'stack' => $this->resolveStackHandlers($channelConfig, $visited),
            'daily' => [$this->createDailyHandler($channelConfig)],
            'stderr' => [$this->createStderrHandler($channelConfig)],
            'null' => [new NullHandler()],
            default => throw new ConfigurationException(sprintf(
                'Unsupported log driver "%s" for channel "%s".',
                $driver,
                $channelName,
            )),
        };
    }

    /**
     * @param  array<array-key, mixed>  $channelConfig
     * @param  array<string, true>  $visited
     * @return list<HandlerInterface>
     */
    private function resolveStackHandlers(array $channelConfig, array $visited): array
    {
        $subChannels = is_array($channelConfig['channels'] ?? null) ? $channelConfig['channels'] : [];
        $handlers = [];

        foreach ($subChannels as $subChannel) {
            if (! is_string($subChannel)) {
                continue;
            }

            foreach ($this->resolveHandlers($subChannel, $visited) as $handler) {
                $handlers[] = $handler;
            }
        }

        return $handlers === [] ? [new NullHandler()] : $handlers;
    }

    /**
     * @param  array<array-key, mixed>  $channelConfig
     */
    private function createDailyHandler(array $channelConfig): HandlerInterface
    {
        $fileName = is_string($channelConfig['path'] ?? null) ? $channelConfig['path'] : 'larapix.log';
        $path = str_starts_with($fileName, '/')
            ? $fileName
            : rtrim($this->logsPath, '/') . '/' . ltrim($fileName, '/');

        $days = is_int($channelConfig['days'] ?? null) ? $channelConfig['days'] : 14;
        $level = $this->parseLevel(is_string($channelConfig['level'] ?? null) ? $channelConfig['level'] : 'debug');

        $handler = new RotatingFileHandler($path, $days, $level);
        $handler->setFormatter(new JsonFormatter());

        return $handler;
    }

    /**
     * @param  array<array-key, mixed>  $channelConfig
     */
    private function createStderrHandler(array $channelConfig): HandlerInterface
    {
        $level = $this->parseLevel(is_string($channelConfig['level'] ?? null) ? $channelConfig['level'] : 'debug');
        $handler = new StreamHandler('php://stderr', $level);
        $handler->setFormatter(new JsonFormatter());

        return $handler;
    }

    private function parseLevel(string $level): Level
    {
        return match (strtolower(trim($level))) {
            'debug' => Level::Debug,
            'info' => Level::Info,
            'notice' => Level::Notice,
            'warning' => Level::Warning,
            'error' => Level::Error,
            'critical' => Level::Critical,
            'alert' => Level::Alert,
            'emergency' => Level::Emergency,
            default => throw new ConfigurationException(sprintf(
                'Invalid log level "%s". Expected one of: debug, info, notice, warning, error, critical, alert, emergency.',
                $level,
            )),
        };
    }
}
