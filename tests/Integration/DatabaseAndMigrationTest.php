<?php

declare(strict_types=1);

use App\Modules\User\UserRepositoryInterface;
use Database\Seeders\DatabaseSeeder;
use Larapix\Core\Application\Application;
use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Database\DatabaseManager;
use Larapix\Core\Database\MigrationRunner;
use Larapix\Core\Database\SeederRunner;

it('keeps database connections lazy during bootstrap and validates default connection config', function (): void {
    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()->boot(RuntimeMode::Console);

    $database = $app->container()->make(DatabaseManager::class);

    // Lazy guarantee: DatabaseManager has not booted PDO connections merely from Application::boot()
    expect($database->isBooted())->toBeFalse();

    $app->config()->set('database.default', 'missing_driver');

    expect(static fn() => $database->boot())
        ->toThrow(ConfigurationException::class, 'is not configured');
});

it('runs native Illuminate migrations, Eloquent CRUD, and DatabaseSeeder against SQLite :memory:', function (): void {
    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()->boot(RuntimeMode::Console);

    $database = $app->container()->make(DatabaseManager::class);
    $migrator = $app->container()->make(MigrationRunner::class);
    $statusBefore = $migrator->status();

    expect($statusBefore)->toHaveCount(8)
        ->and($statusBefore[0]['ran'])->toBeFalse();

    $ran = $migrator->migrate();

    expect($ran)->toHaveCount(8)
        ->and($database->schema()->hasTable('users'))->toBeTrue()
        ->and($database->schema()->hasTable('roles'))->toBeTrue()
        ->and($database->schema()->hasTable('permissions'))->toBeTrue()
        ->and($database->schema()->hasTable('refresh_sessions'))->toBeTrue()
        ->and($database->schema()->hasTable('refresh_token_history'))->toBeTrue()
        ->and($database->schema()->hasTable('auth_otps'))->toBeTrue()
        ->and($database->schema()->hasColumn('auth_otps', 'user_id'))->toBeTrue()
        ->and($database->schema()->hasTable('audit_outbox'))->toBeTrue()
        ->and($database->schema()->hasTable('audit_trails'))->toBeTrue();

    $statusAfter = $migrator->status();
    expect($statusAfter[0]['ran'])->toBeTrue()
        ->and($statusAfter[0]['batch'])->toBe(1);

    $seeder = $app->container()->make(SeederRunner::class);
    $seeder->run(DatabaseSeeder::class);
    $seeder->run(DatabaseSeeder::class);

    $roles = $app->container()->make(\App\Modules\Auth\RbacRepositoryInterface::class)->listRoles();
    $users = $app->container()->make(UserRepositoryInterface::class)->list();
    expect($roles)->toHaveCount(2)
        ->and($users)->toBe([]);

    // Independent table outside Larapix migrations must survive rollback
    $database->connection()->statement('CREATE TABLE external_keep (id INTEGER PRIMARY KEY)');

    $rolledBack = $migrator->rollback();
    expect($rolledBack)->toHaveCount(8)
        ->and($database->schema()->hasTable('users'))->toBeFalse()
        ->and($database->schema()->hasTable('refresh_token_history'))->toBeFalse()
        ->and($database->schema()->hasTable('audit_outbox'))->toBeFalse()
        ->and($database->schema()->hasTable('audit_trails'))->toBeFalse()
        ->and($database->schema()->hasTable('external_keep'))->toBeTrue();
})->skip(! extension_loaded('pdo_sqlite'), 'Requires ext-pdo_sqlite on the PHP runtime.');

it('rolls back leaked uncommitted transactions on worker reset()', function (): void {
    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()->boot(RuntimeMode::Http);

    $migrator = $app->container()->make(MigrationRunner::class);
    $migrator->migrate();

    $database = $app->container()->make(DatabaseManager::class);
    $connection = $database->connection();

    $router = $app->container()->make(\Larapix\Core\Http\Router::class);
    $router->get('/broken-write', static function () use ($connection): never {
        $connection->beginTransaction();
        $connection->table('users')->insert([
            'name' => 'Uncommitted',
            'email' => 'uncommitted@example.com',
            'password' => 'hash',
            'is_active' => true,
        ]);

        throw new RuntimeException('write failed');
    });
    $worker = new \Larapix\Core\Runtime\FrankenPhpWorkerRuntime(
        $app->container()->make(\Larapix\Core\Http\HttpKernel::class),
        new \Larapix\Core\Http\ResponseEmitter(),
    );
    $response = $worker->handleOnce(\Larapix\Core\Http\Request::create('/broken-write'));

    expect($response->getStatusCode())->toBe(500)
        ->and($connection->transactionLevel())->toBe(0)
        ->and($connection->table('users')->count())->toBe(0);
})->skip(! extension_loaded('pdo_sqlite'), 'Requires ext-pdo_sqlite on the PHP runtime.');

it('loads the target user once on name-only update and translates unique constraint conflicts to EmailAlreadyTakenException', function (): void {
    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()->boot(RuntimeMode::Console);

    $app->container()->make(MigrationRunner::class)->migrate();
    $database = $app->container()->make(DatabaseManager::class);
    $users = $app->container()->make(\App\Modules\User\UserService::class);

    $alice = $users->create('Alice', 'alice@db.test', 'SecretPass123!');
    $users->create('Bob', 'bob@db.test', 'SecretPass123!');

    $connection = $database->connection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    $updated = $users->update($alice->id, name: 'Alice Renamed');
    $queries = $connection->getQueryLog();
    $connection->disableQueryLog();

    $selectQueries = array_values(array_filter(
        $queries,
        static fn(array $entry): bool => str_starts_with(strtolower(trim((string) $entry['query'])), 'select'),
    ));

    expect($updated->name)->toBe('Alice Renamed')
        ->and($selectQueries)->toHaveCount(1);

    // Unchanged email succeeds
    expect($users->update($alice->id, email: 'ALICE@db.test')->email)->toBe('alice@db.test');

    // Duplicate email throws EmailAlreadyTakenException via DB unique constraint
    expect(static fn() => $users->update($alice->id, email: 'bob@db.test'))
        ->toThrow(\App\Modules\User\EmailAlreadyTakenException::class);

    // Missing ID throws UserNotFoundException
    expect(static fn() => $users->update(999999, name: 'Missing'))
        ->toThrow(\App\Modules\User\UserNotFoundException::class);
})->skip(! extension_loaded('pdo_sqlite'), 'Requires ext-pdo_sqlite on the PHP runtime.');
