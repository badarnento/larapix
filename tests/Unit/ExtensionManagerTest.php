<?php

declare(strict_types=1);

use Larapix\Core\Application\Application;
use Larapix\Core\Application\ContainerAdapter;
use Larapix\Core\Application\LifecycleException;
use Larapix\Core\Application\LifecycleStage;
use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Extension\AbstractExtension;
use Larapix\Core\Extension\ExtensionException;
use Larapix\Core\Extension\ExtensionManager;
use Larapix\Core\Extension\ExtensionNotEnabledException;
use Larapix\Extensions\Filesystem\StorageInterface;
use Larapix\Extensions\Queue\QueueDispatcherInterface;
use Larapix\Extensions\Redis\RedisClientInterface;
use Larapix\Extensions\Scheduler\SchedulerInterface;

it('keeps all 4 backend extensions disabled by default and throws ExtensionNotEnabledException on resolve', function (): void {
    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()->boot(RuntimeMode::Http);

    $manager = $app->container()->make(ExtensionManager::class);

    expect($manager->all())->toHaveCount(4)
        ->and($manager->enabled())->toBe([])
        ->and($manager->active())->toBe([]);

    $services = [
        SchedulerInterface::class,
        StorageInterface::class,
        QueueDispatcherInterface::class,
        RedisClientInterface::class,
    ];

    foreach ($services as $service) {
        expect(static fn() => $app->container()->make($service))
            ->toThrow(ExtensionNotEnabledException::class);
    }
});

it('rejects unsupported filesystem and queue drivers fail-fast instead of silently falling back', function (): void {
    /** @var Application $fsApp */
    $fsApp = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $fsApp->withoutEnvLoading()
        ->withFeatureOverrides(['filesystem' => ['enabled' => true, 'driver' => 's3']]);

    try {
        $fsApp->boot(RuntimeMode::Http);
        test()->fail('Expected LifecycleException for unsupported filesystem driver.');
    } catch (LifecycleException $exception) {
        expect($exception->stage())->toBe(LifecycleStage::ExtensionRegistration)
            ->and($exception->getMessage())->toContain('Unsupported filesystem driver "s3"');
    }

    /** @var Application $queueApp */
    $queueApp = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $queueApp->withoutEnvLoading()
        ->withFeatureOverrides(['queue' => ['enabled' => true, 'driver' => 'illuminate']]);

    try {
        $queueApp->boot(RuntimeMode::Http);
        test()->fail('Expected LifecycleException for unsupported queue driver.');
    } catch (LifecycleException $exception) {
        expect($exception->stage())->toBe(LifecycleStage::ExtensionRegistration)
            ->and($exception->getMessage())->toContain('Unsupported queue driver "illuminate"');
    }
});

it('detects circular extension dependencies cleanly', function (): void {
    $extA = new class extends AbstractExtension {
        public function name(): string
        {
            return 'ext-a';
        }

        public function dependencies(array $config = []): array
        {
            return ['ext-b'];
        }
    };

    $extB = new class extends AbstractExtension {
        public function name(): string
        {
            return 'ext-b';
        }

        public function dependencies(array $config = []): array
        {
            return ['ext-a'];
        }
    };

    $manager = new ExtensionManager();
    $manager->discover([$extA, $extB], new ContainerAdapter());

    expect(static fn() => $manager->validate([
        'ext-a' => ['enabled' => true],
        'ext-b' => ['enabled' => true],
    ], RuntimeMode::Http))
        ->toThrow(ExtensionException::class, 'Circular extension dependency detected: ext-a -> ext-b -> ext-a');
});

it('never activates Scheduler extension during HTTP requests even when enabled', function (): void {
    /** @var Application $httpApp */
    $httpApp = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $httpApp->withoutEnvLoading()
        ->withFeatureOverrides(['scheduler' => ['enabled' => true]])
        ->boot(RuntimeMode::Http);

    $httpManager = $httpApp->container()->make(ExtensionManager::class);

    expect($httpManager->isEnabled('scheduler'))->toBeTrue()
        ->and($httpManager->isActive('scheduler'))->toBeFalse()
        ->and($httpApp->container()->bound(SchedulerInterface::class))->toBeFalse();

    /** @var Application $consoleApp */
    $consoleApp = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $consoleApp->withoutEnvLoading()
        ->withFeatureOverrides(['scheduler' => ['enabled' => true]])
        ->boot(RuntimeMode::Console);

    $consoleManager = $consoleApp->container()->make(ExtensionManager::class);

    expect($consoleManager->isActive('scheduler'))->toBeTrue()
        ->and($consoleApp->container()->make(SchedulerInterface::class))->toBeInstanceOf(SchedulerInterface::class);
});
