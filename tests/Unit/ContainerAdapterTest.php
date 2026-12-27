<?php

declare(strict_types=1);

use Larapix\Core\Application\ContainerAdapter;

it('binds transient, singleton, instance, and scoped services accurately', function (): void {
    $container = new ContainerAdapter();

    $container->bind('transient', static fn(): stdClass => new stdClass());
    $container->singleton('singleton', static fn(): stdClass => new stdClass());
    $container->scoped('scoped', static fn(): stdClass => new stdClass());

    $fixed = new stdClass();
    $container->instance('fixed', $fixed);

    expect($container->make('transient'))->not->toBe($container->make('transient'))
        ->and($container->make('singleton'))->toBe($container->make('singleton'))
        ->and($container->make('fixed'))->toBe($fixed)
        ->and($container->bound('fixed'))->toBeTrue()
        ->and($container->has('fixed'))->toBeTrue()
        ->and($container->get('fixed'))->toBe($fixed);

    $scopedFirst = $container->make('scoped');
    $scopedSecond = $container->make('scoped');

    expect($scopedFirst)->toBe($scopedSecond);

    // Worker-mode cleanup must flush scoped bindings while preserving singletons
    $singletonBefore = $container->make('singleton');
    $container->forgetScopedInstances();

    expect($container->make('scoped'))->not->toBe($scopedFirst)
        ->and($container->make('singleton'))->toBe($singletonBefore);
});

it('invokes resolving callbacks when resolving bound abstracts', function (): void {
    $container = new ContainerAdapter();
    $resolved = false;

    $container->bind('service', static fn(): stdClass => new stdClass());
    $container->resolving('service', static function () use (&$resolved): void {
        $resolved = true;
    });

    $container->make('service');

    expect($resolved)->toBeTrue();
});
