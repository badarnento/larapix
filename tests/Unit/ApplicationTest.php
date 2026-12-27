<?php

declare(strict_types=1);

use Illuminate\Contracts\Events\Dispatcher as IlluminateEventDispatcherContract;
use Larapix\Core\Application\Application;
use Larapix\Core\Application\LifecycleException;
use Larapix\Core\Application\LifecycleStage;
use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Application\ServiceProvider;
use Larapix\Core\Application\Uuid;
use Larapix\Core\Contracts\ApplicationInterface;
use Larapix\Core\Contracts\AuthenticatableInterface;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Http\RequestContext;
use Psr\Log\LoggerInterface;

it('boots via bootstrap/app.php with all 13 lifecycle stages and all 4 backend extensions disabled by default', function (): void {
    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()->boot(RuntimeMode::Http);

    expect($app->isBooted())->toBeTrue()
        ->and($app->runtimeMode())->toBe(RuntimeMode::Http)
        ->and($app->completedStages())->toBe(LifecycleStage::cases())
        ->and($app->container()->make(ApplicationInterface::class))->toBe($app)
        ->and($app->container()->make(ConfigInterface::class))->toBe($app->config())
        ->and($app->container()->make(LoggerInterface::class))->toBeInstanceOf(LoggerInterface::class)
        ->and($app->features())->toBe([
            'scheduler' => false,
            'filesystem' => false,
            'queue' => false,
            'redis' => false,
        ]);
});

it('rejects booting an already booted application', function (): void {
    $app = (new Application(dirname(__DIR__, 2)))->withoutEnvLoading();
    $app->boot(RuntimeMode::Console);

    expect(static fn() => $app->boot(RuntimeMode::Console))
        ->toThrow(LifecycleException::class, 'already been booted');
});

it('wraps stage failures with the failing LifecycleStage diagnostic', function (): void {
    $failingProvider = new class extends ServiceProvider {
        public function register(ContainerInterface $container): void
        {
            throw new RuntimeException('Broken provider registration');
        }
    };

    $app = (new Application(dirname(__DIR__, 2)))
        ->withoutEnvLoading()
        ->withProviders([$failingProvider]);

    try {
        $app->boot(RuntimeMode::Console);
        test()->fail('Expected LifecycleException was not thrown.');
    } catch (LifecycleException $exception) {
        expect($exception->stage())->toBe(LifecycleStage::ProviderRegistration)
            ->and($exception->getMessage())->toContain('Lifecycle stage 9 (Provider Registration) failed')
            ->and($exception->getMessage())->toContain('Broken provider registration');
    }
});

it('registers and boots custom service providers and dispatches events via Illuminate Dispatcher', function (): void {
    $events = [];

    $provider = new class ($events) extends ServiceProvider {
        /** @param array<int, string> $events */
        public function __construct(private array &$events) {}

        public function register(ContainerInterface $container): void
        {
            $this->events[] = 'register';
            $container->singleton('demo.greeting', static fn(): string => 'hello-larapix');
        }

        public function boot(ApplicationInterface $app): void
        {
            $this->events[] = 'boot';
        }
    };

    $app = (new Application(dirname(__DIR__, 2)))
        ->withoutEnvLoading()
        ->withProviders([$provider]);

    $app->boot(RuntimeMode::Console);

    $dispatcher = $app->container()->make(IlluminateEventDispatcherContract::class);
    $captured = null;
    $dispatcher->listen('demo.event', static function (string $payload) use (&$captured): void {
        $captured = $payload;
    });
    $dispatcher->dispatch('demo.event', ['ok']);

    expect($events)->toBe(['register', 'boot'])
        ->and($app->container()->make('demo.greeting'))->toBe('hello-larapix')
        ->and($captured)->toBe('ok');
});

it('resets RequestContext cleanly via ResettableRegistry across simulated worker requests', function (): void {
    $app = (new Application(dirname(__DIR__, 2)))->withoutEnvLoading();
    $app->boot(RuntimeMode::Http);

    $context = $app->container()->make(RequestContext::class);
    $firstId = $context->requestId();

    $user = new class implements AuthenticatableInterface {
        public function getAuthIdentifier(): int|string
        {
            return 42;
        }

        public function getAuthClaims(): array
        {
            return ['role' => 'admin'];
        }
    };

    $context->setUser($user);
    $context->setAttribute('tenant', 'acme');

    expect(Uuid::isValid($firstId))->toBeTrue()
        ->and($context->user()?->getAuthIdentifier())->toBe(42)
        ->and($context->attribute('tenant'))->toBe('acme');

    $app->resettables()->resetAll();

    expect($context->requestId())->not->toBe($firstId)
        ->and(Uuid::isValid($context->requestId()))->toBeTrue()
        ->and($context->user())->toBeNull()
        ->and($context->attributes())->toBe([]);
});
