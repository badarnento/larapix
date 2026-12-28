<?php

declare(strict_types=1);

use Larapix\Core\Application\ConfigLoader;
use Larapix\Core\Application\ConfigRepository;
use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Application\RuntimeConfigValidator;

it('reads typed values via dot notation and rejects mismatched types', function (): void {
    $config = new ConfigRepository([
        'app' => [
            'name' => 'Larapix',
            'debug' => true,
            'port' => 8000,
            'tags' => ['api', 'modular'],
        ],
    ]);

    expect($config->has('app.name'))->toBeTrue()
        ->and($config->string('app.name'))->toBe('Larapix')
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
    $tempDir = sys_get_temp_dir() . '/larapix-config-test-' . bin2hex(random_bytes(4));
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
            'http' => ['driver' => 'frankenphp', 'host' => '0.0.0.0', 'port' => 8410],
            'frankenphp' => ['worker_count' => 4, 'max_requests' => 1000],
        ],
    ]);

    $validator->validate($valid);

    $invalidDriver = new ConfigRepository([
        'runtime' => ['http' => ['driver' => 'apache']],
    ]);

    expect(static fn() => $validator->validate($invalidDriver))
        ->toThrow(ConfigurationException::class, 'Invalid HTTP runtime driver');

    $invalidWorkers = new ConfigRepository([
        'runtime' => ['frankenphp' => ['worker_count' => 0]],
    ]);

    expect(static fn() => $validator->validate($invalidWorkers))
        ->toThrow(ConfigurationException::class, 'Invalid FrankenPHP worker count');
});

it('preserves deployment variables available only through getenv when loading dotenv', function (): void {
    $dir = sys_get_temp_dir() . '/larapix-env-' . bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir . '/.env', "LARAPIX_TEST_SOURCE=file\nLARAPIX_TEST_ONLY_FILE=local\n");
    putenv('LARAPIX_TEST_SOURCE=process');
    try {
        (new Larapix\Core\Application\EnvLoader())->load($dir);
        expect(Larapix\Core\Application\Env::string('LARAPIX_TEST_SOURCE'))->toBe('process')
            ->and(Larapix\Core\Application\Env::string('LARAPIX_TEST_ONLY_FILE'))->toBe('local')
            ->and(getenv('LARAPIX_TEST_ONLY_FILE'))->toBeFalse();
    } finally {
        putenv('LARAPIX_TEST_SOURCE');
        unset($_ENV['LARAPIX_TEST_SOURCE'], $_SERVER['LARAPIX_TEST_SOURCE'], $_ENV['LARAPIX_TEST_ONLY_FILE'], $_SERVER['LARAPIX_TEST_ONLY_FILE']);
        unlink($dir . '/.env');
        rmdir($dir);
    }
});
