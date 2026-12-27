<?php

declare(strict_types=1);

use Larapix\Core\Module\ModuleDependencyResolver;
use Larapix\Core\Module\ModuleException;
use Larapix\Core\Module\ModuleManifest;

function makeManifest(string $name, array $dependencies = [], bool $enabled = true): ModuleManifest
{
    return new ModuleManifest(
        name: $name,
        version: '1.0.0',
        enabled: $enabled,
        dependencies: $dependencies,
        providers: [],
        routes: null,
        config: null,
        basePath: '/tmp/' . $name,
    );
}

it('resolves modules in deterministic topological order with capability dependencies', function (): void {
    $resolver = new ModuleDependencyResolver();

    $ordered = $resolver->resolve(
        manifests: [
            makeManifest('order', ['user', 'payment']),
            makeManifest('payment', ['database']),
            makeManifest('user', ['auth', 'database']),
            makeManifest('auth', ['core']),
            makeManifest('disabled-legacy', ['non-existent-dep'], enabled: false),
        ],
        availableCapabilities: ['core', 'database'],
    );

    $names = array_map(static fn(ModuleManifest $m): string => $m->name, $ordered);

    expect($names)->toBe(['auth', 'payment', 'user', 'order']);
});

it('rejects duplicate module registrations', function (): void {
    $resolver = new ModuleDependencyResolver();

    expect(static fn() => $resolver->resolve([
        makeManifest('user'),
        makeManifest('user', enabled: false),
    ]))->toThrow(ModuleException::class, 'Duplicate module registration detected for "user"');
});

it('rejects missing dependencies', function (): void {
    $resolver = new ModuleDependencyResolver();

    expect(static fn() => $resolver->resolve([
        makeManifest('billing', ['stripe']),
    ]))->toThrow(ModuleException::class, 'depends on "stripe", which is not registered');
});

it('rejects dependencies on disabled modules', function (): void {
    $resolver = new ModuleDependencyResolver();

    expect(static fn() => $resolver->resolve([
        makeManifest('auth', enabled: false),
        makeManifest('user', ['auth']),
    ]))->toThrow(ModuleException::class, 'depends on "auth", which is currently disabled');
});

it('detects circular dependencies and reports the full cycle chain', function (): void {
    $resolver = new ModuleDependencyResolver();

    expect(static fn() => $resolver->resolve([
        makeManifest('alpha', ['beta']),
        makeManifest('beta', ['gamma']),
        makeManifest('gamma', ['alpha']),
    ]))->toThrow(ModuleException::class, 'Circular module dependency detected: alpha -> beta -> gamma -> alpha');
});
