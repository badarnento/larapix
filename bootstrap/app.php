<?php

declare(strict_types=1);

use Larapix\Core\Application\Application;
use Larapix\Core\Contracts\ServiceProviderInterface;
use Larapix\Core\Extension\ExtensionInterface;
use Larapix\Core\Module\ModuleManifest;

$basePath = dirname(__DIR__);
$app = new Application($basePath);

/** @var list<class-string<ServiceProviderInterface>|ServiceProviderInterface> $providers */
$providers = require __DIR__ . '/providers.php';

/** @var list<string|ModuleManifest> $modules */
$modules = is_file(__DIR__ . '/modules.php') ? require __DIR__ . '/modules.php' : [];

/** @var list<class-string<ExtensionInterface>|ExtensionInterface> $extensions */
$extensions = is_file(__DIR__ . '/extensions.php') ? require __DIR__ . '/extensions.php' : [];

return $app
    ->withProviders($providers)
    ->withModules($modules)
    ->withExtensions($extensions);
