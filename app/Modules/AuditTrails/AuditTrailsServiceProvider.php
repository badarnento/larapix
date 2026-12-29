<?php

declare(strict_types=1);

namespace App\Modules\AuditTrails;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Larapix\Core\Application\EventDispatcher;
use Larapix\Core\Application\ServiceProvider;
use Larapix\Core\Contracts\ApplicationInterface;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Database\DatabaseManager;
use Larapix\Core\Http\RequestContext;
use Larapix\Core\Module\ModuleManager;
use Psr\Log\LoggerInterface;

final class AuditTrailsServiceProvider extends ServiceProvider
{
    public function register(ContainerInterface $container): void
    {
        $container->singleton(
            AuditTableResolver::class,
            static fn(): AuditTableResolver => new AuditTableResolver(
                $container->make(ConfigInterface::class),
            ),
        );

        $container->singleton(
            AuditPolicyResolver::class,
            static fn(): AuditPolicyResolver => new AuditPolicyResolver(
                modules: $container->make(ModuleManager::class),
                tables: $container->make(AuditTableResolver::class),
            ),
        );

        $container->singleton(
            AuditAttributeSanitizer::class,
            static function () use ($container): AuditAttributeSanitizer {
                $config = $container->make(ConfigInterface::class);
                $auditExcludes = array_values(array_filter(
                    $config->array('audit.global_exclude', []),
                    'is_string',
                ));
                $logRedacted = array_values(array_filter(
                    $config->array('logging.redacted_keys', []),
                    'is_string',
                ));

                return new AuditAttributeSanitizer(array_values(array_unique([...$auditExcludes, ...$logRedacted])));
            },
        );

        $container->singleton(
            AuditOutboxWriter::class,
            static function () use ($container): AuditOutboxWriter {
                $config = $container->make(ConfigInterface::class);

                return new AuditOutboxWriter(
                    tables: $container->make(AuditTableResolver::class),
                    sanitizer: $container->make(AuditAttributeSanitizer::class),
                    maxAttempts: $config->int('audit.worker.max_attempts', 5),
                );
            },
        );

        $container->singleton(
            AuditModelEventListener::class,
            static function () use ($container): AuditModelEventListener {
                $config = $container->make(ConfigInterface::class);
                $defaultConnection = $config->string('database.default', 'pgsql');
                $rawConnection = $config->get('audit.connection');
                $expectedConnection = is_string($rawConnection) && trim($rawConnection) !== ''
                    ? trim($rawConnection)
                    : $defaultConnection;

                return new AuditModelEventListener(
                    policy: $container->make(AuditPolicyResolver::class),
                    sanitizer: $container->make(AuditAttributeSanitizer::class),
                    outbox: $container->make(AuditOutboxWriter::class),
                    context: $container->make(RequestContext::class),
                    requireTransaction: $config->bool('audit.require_transaction', true),
                    expectedConnectionName: $expectedConnection,
                    defaultConnectionName: $defaultConnection,
                );
            },
        );

        $container->singleton(
            AuditOutboxProcessor::class,
            static function () use ($container): AuditOutboxProcessor {
                $config = $container->make(ConfigInterface::class);
                $rawConnection = $config->get('audit.connection');
                $connectionName = is_string($rawConnection) && trim($rawConnection) !== '' ? trim($rawConnection) : null;

                return new AuditOutboxProcessor(
                    database: $container->make(DatabaseManager::class),
                    tables: $container->make(AuditTableResolver::class),
                    sanitizer: $container->make(AuditAttributeSanitizer::class),
                    logger: $container->make(LoggerInterface::class),
                    defaultBatchSize: $config->int('audit.worker.batch_size', 100),
                    retryBackoffSeconds: $config->int('audit.worker.retry_backoff_seconds', 30),
                    lockTimeoutSeconds: $config->int('audit.worker.lock_timeout_seconds', 120),
                    connectionName: $connectionName,
                );
            },
        );

        $container->singleton(
            AuditTrailRepository::class,
            static function () use ($container): AuditTrailRepository {
                $config = $container->make(ConfigInterface::class);
                $rawConnection = $config->get('audit.connection');
                $connectionName = is_string($rawConnection) && trim($rawConnection) !== '' ? trim($rawConnection) : null;

                return new AuditTrailRepository(
                    database: $container->make(DatabaseManager::class),
                    tables: $container->make(AuditTableResolver::class),
                    connectionName: $connectionName,
                );
            },
        );
    }

    public function boot(ApplicationInterface $app): void
    {
        $container = $app->container();

        if (! $container->has(Dispatcher::class)) {
            return;
        }

        $dispatcher = $container->make(Dispatcher::class);

        $registerPriority = static function (string $pattern, Closure $listener) use ($dispatcher): void {
            if ($dispatcher instanceof EventDispatcher) {
                $dispatcher->prependWildcard($pattern, $listener);

                return;
            }

            $dispatcher->listen($pattern, $listener);
        };

        $registerPriority(
            'eloquent.saving: *',
            static function (string $eventName, array $payload) use ($container): void {
                $model = $payload[0] ?? null;

                if ($model instanceof Model) {
                    $container->make(AuditModelEventListener::class)->handleSaving($model);
                }
            },
        );

        $beforeEvents = [
            'creating' => 'created',
            'updating' => 'updated',
            'deleting' => 'deleted',
            'restoring' => 'restored',
        ];

        foreach ($beforeEvents as $beforeEvent => $mappedEvent) {
            $registerPriority(
                'eloquent.' . $beforeEvent . ': *',
                static function (string $eventName, array $payload) use ($container, $mappedEvent): void {
                    $model = $payload[0] ?? null;

                    if ($model instanceof Model) {
                        $container->make(AuditModelEventListener::class)->handleBeforeMutation($mappedEvent, $model);
                    }
                },
            );
        }

        foreach (['created', 'updated', 'deleted', 'restored'] as $lifecycleEvent) {
            $registerPriority(
                'eloquent.' . $lifecycleEvent . ': *',
                static function (string $eventName, array $payload) use ($container, $lifecycleEvent): void {
                    $model = $payload[0] ?? null;

                    if ($model instanceof Model) {
                        $container->make(AuditModelEventListener::class)->handleModelEvent($lifecycleEvent, $model);
                    }
                },
            );
        }
    }
}
