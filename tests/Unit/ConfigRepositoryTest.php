<?php

declare(strict_types=1);

use Larapi\Core\Application\ConfigLoader;
use Larapi\Core\Application\ConfigRepository;
use Larapi\Core\Application\ConfigurationException;
use Larapi\Core\Application\RuntimeConfigValidator;

it('reads typed values via dot notation and rejects mismatched types', function (): void {
    $config = new ConfigRepository([
        'app' => [
            'name' => 'Larapi',
            'debug' => true,
            'port' => 8000,
            'tags' => ['api', 'modular'],
        ],
    ]);

    expect($config->has('app.name'))->toBeTrue()
        ->and($config->string('app.name'))->toBe('Larapi')
        ->and($config->bool('app.debug'))->toBeTrue()
        ->and($config->int('app.port'))->toBe(8000)
        ->and($config->array('app.tags'))->toBe(['api', 'modular'])
        ->and($config->string('app.missing', 'fallback'))->toBe('fallback');

    expect(static fn(): int => $config->int('app.name'))
        ->toThrow(ConfigurationException::class, 'must be of type int');

    expect(static fn(): string => $config->string('app.missing'))
        ->toThrow(ConfigurationException::class, 'is missing');
});

it('loads directory config files and prefers compiled cache when present', function (): void {
    $tempDir = sys_get_temp_dir() . '/larapi-config-test-' . bin2hex(random_bytes(4));
    mkdir($tempDir, 0777, true);

    try {
        file_put_contents($tempDir . '/app.php', "<?php return ['name' => 'FromDir'];");
        $cacheFile = $tempDir . '/cached.php';

        $loader = new ConfigLoader();
        $fromDir = $loader->load($tempDir, $cacheFile);

        expect($fromDir->string('app.name'))->toBe('FromDir');

        file_put_contents($cacheFile, "<?php return ['app' => ['name' => 'FromCache']];");
        $fromCache = $loader->load($tempDir, $cacheFile);

        expect($fromCache->string('app.name'))->toBe('FromCache');
    } finally {
        array_map('unlink', glob($tempDir . '/*.php') ?: []);
        rmdir($tempDir);
    }
});

it('validates runtime configuration strictly', function (): void {
    $validator = new RuntimeConfigValidator();

    $valid = new ConfigRepository([
        'runtime' => [
            'http' => ['driver' => 'frankenphp', 'host' => '0.0.0.0', 'port' => 8080],
            'frankenphp' => ['mode' => 'worker', 'worker_count' => 4, 'max_requests' => 1000],
        ],
    ]);

    $validator->validate($valid);

    $invalidDriver = new ConfigRepository([
        'runtime' => ['http' => ['driver' => 'apache']],
    ]);

    expect(static fn() => $validator->validate($invalidDriver))
        ->toThrow(ConfigurationException::class, 'Invalid HTTP runtime driver');

    $invalidMode = new ConfigRepository([
        'runtime' => ['frankenphp' => ['mode' => 'cluster']],
    ]);

    expect(static fn() => $validator->validate($invalidMode))
        ->toThrow(ConfigurationException::class, 'Invalid FrankenPHP mode');
});
