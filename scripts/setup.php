<?php

declare(strict_types=1);

use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Database\DatabaseManager;

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
if (! is_file($root . '/.env') && ! copy($root . '/.env.example', $root . '/.env')) {
    throw new RuntimeException('Could not initialize .env.');
}

foreach (['storage/app', 'storage/logs', 'storage/cache', 'storage/framework/cache'] as $directory) {
    $path = $root . '/' . $directory;
    if (! is_dir($path) && ! mkdir($path, 0775, true) && ! is_dir($path)) {
        throw new RuntimeException('Could not initialize ' . $directory);
    }
}

$app = require $root . '/bootstrap/app.php';
$app->boot(RuntimeMode::Console);
if ($app->config()->string('database.default') === 'sqlite') {
    $app->container()->make(DatabaseManager::class)->boot();
}
