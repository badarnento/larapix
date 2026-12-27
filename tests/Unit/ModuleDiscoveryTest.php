<?php

declare(strict_types=1);

use Larapix\Core\Module\ModuleDiscovery;
use Larapix\Core\Module\ModuleException;
use Larapix\Core\Module\ModuleManifest;

function removeTempTree(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    $items = scandir($dir);

    if ($items === false) {
        return;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $path = $dir . '/' . $item;

        if (is_dir($path)) {
            removeTempTree($path);
        } else {
            unlink($path);
        }
    }

    rmdir($dir);
}

it('discovers explicit, scanned, and Composer external modules without duplicates and supports compiled caching', function (): void {
    $temp = sys_get_temp_dir() . '/larapix-mod-disc-' . bin2hex(random_bytes(4));
    mkdir($temp . '/modules/Alpha', 0777, true);
    mkdir($temp . '/modules/Beta', 0777, true);
    mkdir($temp . '/vendor/composer', 0777, true);
    mkdir($temp . '/vendor/acme/ext-mod', 0777, true);

    try {
        file_put_contents($temp . '/modules/Alpha/module.php', "<?php return ['name' => 'alpha', 'version' => '1.0.0'];");
        file_put_contents($temp . '/modules/Beta/module.php', "<?php return ['name' => 'beta', 'version' => '2.0.0', 'dependencies' => ['alpha']];");
        file_put_contents($temp . '/vendor/acme/ext-mod/module.php', "<?php return ['name' => 'acme-ext', 'version' => '0.5.0'];");

        file_put_contents($temp . '/vendor/composer/installed.json', json_encode([
            'packages' => [
                [
                    'name' => 'acme/ext-mod',
                    'install-path' => '../acme/ext-mod',
                    'extra' => [
                        'larapix' => [
                            'modules' => ['module.php'],
                        ],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        $discovery = new ModuleDiscovery();

        $manifests = $discovery->discover(
            explicitEntries: [$temp . '/modules/Alpha/module.php'],
            scanDirectories: [$temp . '/modules'],
            composerInstalledJson: $temp . '/vendor/composer/installed.json',
        );

        $names = array_map(static fn(ModuleManifest $m): string => $m->name, $manifests);
        expect($names)->toBe(['alpha', 'beta', 'acme-ext']);

        // Compile cache and prove compiled cache overrides directory scanning
        $cacheFile = $temp . '/cache/modules.php';
        $discovery->compileCache($cacheFile, [$manifests[0]]);

        $fromCache = $discovery->discover(
            explicitEntries: [$temp . '/modules/Beta/module.php'],
            cacheFile: $cacheFile,
            scanDirectories: [$temp . '/modules'],
        );

        expect(array_map(static fn(ModuleManifest $m): string => $m->name, $fromCache))->toBe(['alpha']);
    } finally {
        removeTempTree($temp);
    }
});

it('rejects malformed module manifests with clear errors', function (): void {
    expect(static fn() => ModuleManifest::fromArray(['name' => 'Invalid Name!'], '/tmp'))
        ->toThrow(ModuleException::class, 'lowercase slug');

    expect(static fn() => ModuleManifest::fromArray(['name' => 'demo', 'providers' => [stdClass::class]], '/tmp'))
        ->toThrow(ModuleException::class, 'must implement');
});
