<?php

declare(strict_types=1);

use App\Modules\AuditTrails\AuditAttributeSanitizer;
use App\Modules\AuditTrails\AuditOutboxProcessor;
use App\Modules\AuditTrails\AuditOutboxWriter;
use App\Modules\AuditTrails\AuditTableResolver;
use App\Modules\AuditTrails\AuditTrailRepository;
use App\Modules\AuditTrails\AuditTransactionRequiredException;
use App\Modules\AuditTrails\Commands\AuditFailedOutboxCommand;
use App\Modules\AuditTrails\Commands\AuditProcessOutboxCommand;
use App\Modules\AuditTrails\Commands\AuditPruneCommand;
use App\Modules\AuditTrails\Commands\AuditRetryOutboxCommand;
use App\Modules\Auth\AuthIdentity;
use App\Modules\Auth\RbacRepositoryInterface;
use App\Modules\User\UserModel;
use App\Modules\User\UserService;
use Illuminate\Database\Schema\Blueprint;
use Larapix\Core\Application\Application;
use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Contracts\ApplicationInterface;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Contracts\ServiceProviderInterface;
use Larapix\Core\Database\DatabaseManager;
use Larapix\Core\Database\MigrationRunner;
use Larapix\Core\Http\HttpKernel;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\RequestContext;
use Larapix\Core\Module\ModuleDiscovery;
use Larapix\Core\Module\ModuleException;
use Larapix\Core\Module\ModuleManifest;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Helper to boot a SQLite-backed Larapix app with custom module manifests for AuditTrails tests.
 *
 * @param  list<string|ModuleManifest>  $manifests
 * @param  array<string, mixed>  $configOverrides
 */
function bootAuditApp(array $manifests, RuntimeMode $mode = RuntimeMode::Http, array $configOverrides = []): Application
{
    $root = dirname(__DIR__, 2);
    /** @var list<class-string<\Larapix\Core\Contracts\ServiceProviderInterface>|\Larapix\Core\Contracts\ServiceProviderInterface> $providers */
    $providers = require $root . '/bootstrap/providers.php';

    if ($configOverrides !== []) {
        $providers[] = new class ($configOverrides) implements ServiceProviderInterface {
            /**
             * @param  array<string, mixed>  $overrides
             */
            public function __construct(private readonly array $overrides) {}

            public function register(ContainerInterface $container): void
            {
                $config = $container->make(ConfigInterface::class);
                foreach ($this->overrides as $key => $value) {
                    $config->set($key, $value);
                }
            }

            public function boot(ApplicationInterface $app): void {}
        };
    }

    /** @var list<class-string<\Larapix\Core\Extension\ExtensionInterface>|\Larapix\Core\Extension\ExtensionInterface> $extensions */
    $extensions = require $root . '/bootstrap/extensions.php';

    $app = new Application($root);
    $app->withoutEnvLoading()
        ->withProviders($providers)
        ->withExtensions($extensions)
        ->withModules($manifests)
        ->boot($mode);

    $app->container()->make(MigrationRunner::class)->migrate();
    $app->container()->make(RbacRepositoryInterface::class)->seedDefaults();

    return $app;
}

/**
 * @param  array<string, mixed>  $payload
 * @return array{status: int, body: mixed}
 */
function auditSendJson(
    HttpKernel $kernel,
    string $method,
    string $uri,
    array $payload = [],
    ?string $bearer = null,
    array $headers = [],
): array {
    $server = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_ORIGIN' => 'http://127.0.0.1:8400',
        'REMOTE_ADDR' => '203.0.113.42',
        'HTTP_USER_AGENT' => 'LarapixAuditTest/1.0',
        ...$headers,
    ];

    if ($bearer !== null) {
        $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $bearer;
    }

    $content = $payload !== [] ? json_encode($payload, JSON_THROW_ON_ERROR) : null;
    $request = Request::create($uri, $method, [], [], [], $server, $content);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    $raw = (string) $response->getContent();

    return [
        'status' => $response->getStatusCode(),
        'body' => $raw !== '' ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : null,
    ];
}

it('validates module-level audit manifest settings, defaults allow_audit_trail to false, and preserves config in compiled cache', function (): void {
    // 1. Default manifest without audit config stays unaudited
    $plain = ModuleManifest::fromArray(['name' => 'catalog'], '/tmp/catalog');
    expect($plain->allowAuditTrail)->toBeFalse()
        ->and($plain->auditEvents)->toBe([])
        ->and($plain->auditExclude)->toBe([])
        ->and($plain->allowsAuditEvent('created'))->toBeFalse();

    // 2. Valid opt-in manifest normalizes events & exclusions and respects enabled flag
    $audited = ModuleManifest::fromArray([
        'name' => 'billing',
        'enabled' => true,
        'allow_audit_trail' => true,
        'audit_events' => ['created', 'UPDATED', 'deleted', 'restored'],
        'audit_exclude' => ['Password_Hash', 'secret_key'],
    ], '/tmp/billing');

    expect($audited->allowAuditTrail)->toBeTrue()
        ->and($audited->auditEvents)->toBe(['created', 'updated', 'deleted', 'restored'])
        ->and($audited->auditExclude)->toBe(['password_hash', 'secret_key'])
        ->and($audited->allowsAuditEvent('created'))->toBeTrue()
        ->and($audited->allowsAuditEvent('restored'))->toBeTrue();

    // Disabled module NEVER allows auditing even if allow_audit_trail=true
    $disabled = ModuleManifest::fromArray([
        'name' => 'archived',
        'enabled' => false,
        'allow_audit_trail' => true,
        'audit_events' => ['created'],
    ], '/tmp/archived');
    expect($disabled->allowsAuditEvent('created'))->toBeFalse();

    // 3. Invalid manifest values fail fast at discovery
    expect(static fn() => ModuleManifest::fromArray([
        'name' => 'bad_bool',
        'allow_audit_trail' => 'yes',
    ], '/tmp/bad'))->toThrow(ModuleException::class, 'allow_audit_trail');

    expect(static fn() => ModuleManifest::fromArray([
        'name' => 'bad_event',
        'allow_audit_trail' => true,
        'audit_events' => ['created', 'viewed'],
    ], '/tmp/bad'))->toThrow(ModuleException::class, 'Unsupported audit event');

    expect(static fn() => ModuleManifest::fromArray([
        'name' => 'bad_exclude',
        'audit_exclude' => 'password',
    ], '/tmp/bad'))->toThrow(ModuleException::class, 'audit_exclude');

    // Explicit null and associative arrays for audit_events / audit_exclude must fail fast
    expect(static fn() => ModuleManifest::fromArray([
        'name' => 'null_events',
        'allow_audit_trail' => true,
        'audit_events' => null,
    ], '/tmp/bad'))->toThrow(ModuleException::class, 'audit_events');

    expect(static fn() => ModuleManifest::fromArray([
        'name' => 'assoc_events',
        'allow_audit_trail' => true,
        'audit_events' => ['first' => 'created'],
    ], '/tmp/bad'))->toThrow(ModuleException::class, 'audit_events');

    expect(static fn() => ModuleManifest::fromArray([
        'name' => 'null_exclude',
        'audit_exclude' => null,
    ], '/tmp/bad'))->toThrow(ModuleException::class, 'audit_exclude');

    expect(static fn() => ModuleManifest::fromArray([
        'name' => 'assoc_exclude',
        'audit_exclude' => ['k' => 'password'],
    ], '/tmp/bad'))->toThrow(ModuleException::class, 'audit_exclude');

    // AuditTrails must NEVER allow auditing itself
    expect(static fn() => ModuleManifest::fromArray([
        'name' => 'audit_trails',
        'allow_audit_trail' => true,
    ], '/tmp/audit_trails'))->toThrow(ModuleException::class, 'audit_trails');

    // 4. Compiled module cache round-trips audit manifest settings cleanly
    $cacheFile = sys_get_temp_dir() . '/larapix-audit-manifest-cache-' . bin2hex(random_bytes(4)) . '.php';
    try {
        $discovery = new ModuleDiscovery();
        $discovery->compileCache($cacheFile, [$audited, $plain]);
        $loaded = $discovery->discover(cacheFile: $cacheFile);

        expect($loaded)->toHaveCount(2)
            ->and($loaded[0]->allowAuditTrail)->toBeTrue()
            ->and($loaded[0]->auditEvents)->toBe(['created', 'updated', 'deleted', 'restored'])
            ->and($loaded[0]->auditExclude)->toBe(['password_hash', 'secret_key'])
            ->and($loaded[1]->allowAuditTrail)->toBeFalse();
    } finally {
        @unlink($cacheFile);
    }
});

it('keeps modules unaudited by default and captures created, updated, deleted, and restored via transactional outbox when enabled', function (): void {
    $root = dirname(__DIR__, 2);

    // 1. Default User module manifest has allow_audit_trail=false -> ZERO outbox rows written
    $defaultApp = bootAuditApp([
        $root . '/app/Modules/Health/module.php',
        $root . '/app/Modules/Auth/module.php',
        $root . '/app/Modules/User/module.php',
        $root . '/app/Modules/AuditTrails/module.php',
    ]);
    $defaultApp->container()->make(UserService::class)->create('Silent User', 'silent@larapix.test', 'SecretPass123!');
    $defaultDb = $defaultApp->container()->make(DatabaseManager::class);
    expect($defaultDb->connection()->table('audit_outbox')->count())->toBe(0);

    // 2. Enable allow_audit_trail=true on a custom fixture module with SoftDeletes model (zero traits/observers required!)
    $tempModuleDir = sys_get_temp_dir() . '/larapix-audit-mod-' . bin2hex(random_bytes(4));
    mkdir($tempModuleDir, 0750, true);
    $modelClass = 'LarapixAuditFixtureItem_' . bin2hex(random_bytes(4));
    $modelFile = $tempModuleDir . '/' . $modelClass . '.php';

    file_put_contents($modelFile, <<<PHP
<?php
declare(strict_types=1);
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class {$modelClass} extends Model
{
    use SoftDeletes;
    protected \$table = 'audit_fixture_items';
    protected \$guarded = [];
    protected \$casts = ['metadata' => 'array'];
}
PHP);
    require_once $modelFile;

    try {
        $fixtureManifest = ModuleManifest::fromArray([
            'name' => 'inventory',
            'enabled' => true,
            'allow_audit_trail' => true,
            'audit_events' => ['created', 'updated', 'deleted', 'restored'],
            'audit_exclude' => ['internal_pin', 'password_hash'],
        ], $tempModuleDir);

        $app = bootAuditApp([
            $root . '/app/Modules/Health/module.php',
            $root . '/app/Modules/Auth/module.php',
            $root . '/app/Modules/User/module.php',
            $root . '/app/Modules/AuditTrails/module.php',
            $fixtureManifest,
        ]);

        $db = $app->container()->make(DatabaseManager::class);
        $db->schema()->create('audit_fixture_items', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('status')->default('draft');
            $table->string('internal_pin')->nullable();
            $table->string('password_hash')->nullable();
            $table->string('pin_hash')->nullable();
            $table->text('metadata')->nullable();
            $table->string('notes')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        // Simulate authenticated HTTP context (including a Bearer token accidentally in user_agent)
        $context = $app->container()->make(RequestContext::class);
        $context->initialize('01950000-0000-7000-8000-000000000001');
        $context->setUser(new AuthIdentity(99, 'auditor@larapix.test', 'Auditor', ['admin'], ['audit_trails.read']));
        $context->setClientMetadata('198.51.100.10', 'LarapixTestClient/2.0 Bearer leakedAgentToken99');

        // CREATE inside transaction -> outbox has 1 pending event; audit_trails still has 0 (strictly asynchronous!)
        /** @var \Illuminate\Database\Eloquent\Model $item */
        $item = new $modelClass();
        $db->transaction(static function () use ($item): void {
            $item->setAttribute('title', 'Widget A');
            $item->setAttribute('status', 'draft');
            $item->setAttribute('internal_pin', '9999');
            $item->setAttribute('password_hash', 'super-secret-hash');
            $item->setAttribute('pin_hash', 'generic-hash-secret');
            $item->setAttribute('metadata', [
                'password' => 'json-nested-pass',
                'api_token' => 'json-nested-token',
                'safe' => 'visible',
            ]);
            $item->setAttribute('notes', 'Auth header Bearer secretToken12345');
            $item->save();
        });

        expect($db->connection()->table('audit_outbox')->where('status', 'pending')->count())->toBe(1)
            ->and($db->connection()->table('audit_trails')->count())->toBe(0);

        // Excluded-only update MUST NOT enqueue a noisy empty audit event
        $db->transaction(static function () use ($item): void {
            $item->setAttribute('internal_pin', '1111');
            $item->save();
        });
        expect($db->connection()->table('audit_outbox')->count())->toBe(1);

        // UPDATE -> captures ONLY changed non-excluded attributes (status changed, title unchanged!)
        $db->transaction(static function () use ($item): void {
            $item->setAttribute('status', 'published');
            $item->save();
        });
        expect($db->connection()->table('audit_outbox')->count())->toBe(2);

        // SOFT DELETE -> refresh so nullable deleted_at is hydrated, then capture TRUE pre-deletion snapshot (deleted_at === null)
        $item->refresh();
        $db->transaction(static function () use ($item): void {
            $item->delete();
        });
        expect($db->connection()->table('audit_outbox')->count())->toBe(3);

        // RESTORE with an additional dirty field -> captures BOTH deleted_at -> null AND title change!
        $db->transaction(static function () use ($item): void {
            $item->setAttribute('title', 'Widget Restored');
            $item->restore();
        });
        expect($db->connection()->table('audit_outbox')->count())->toBe(4);

        // Process asynchronously via `audit:work --once`
        $workTester = new CommandTester(new AuditProcessOutboxCommand($app->container()));
        expect($workTester->execute(['--once' => true]))->toBe(Command::SUCCESS);

        expect($db->connection()->table('audit_outbox')->where('status', 'processed')->count())->toBe(4)
            ->and($db->connection()->table('audit_trails')->count())->toBe(4);

        $repo = $app->container()->make(AuditTrailRepository::class);
        $all = $repo->paginate(['module' => 'inventory'], limit: 20, offset: 0)['items'];
        $byEvent = [];
        foreach ($all as $rec) {
            $byEvent[$rec->event] = $rec;
        }

        // Verify created record: excluded fields, *_hash, JSON-cast nested secrets, and user_agent Bearer all redacted
        expect($byEvent['created']->newValues)->toHaveKey('title', 'Widget A')
            ->and($byEvent['created']->newValues)->not->toHaveKey('internal_pin')
            ->and($byEvent['created']->newValues)->not->toHaveKey('password_hash')
            ->and($byEvent['created']->newValues)->not->toHaveKey('pin_hash')
            ->and($byEvent['created']->newValues['metadata'])->toBe([
                'password' => '[REDACTED]',
                'api_token' => '[REDACTED]',
                'safe' => 'visible',
            ])
            ->and($byEvent['created']->newValues['notes'])->toBe('Auth header Bearer [REDACTED]')
            ->and($byEvent['created']->oldValues)->toBe([])
            ->and($byEvent['created']->actorType)->toBe('user')
            ->and($byEvent['created']->actorId)->toBe('99')
            ->and($byEvent['created']->requestId)->toBe('01950000-0000-7000-8000-000000000001')
            ->and($byEvent['created']->ipAddress)->toBe('198.51.100.10')
            ->and($byEvent['created']->userAgent)->toBe('LarapixTestClient/2.0 Bearer [REDACTED]');

        // Verify updated record: ONLY changed attributes (status), NOT unchanged title!
        expect($byEvent['updated']->oldValues)->toHaveKey('status', 'draft')
            ->and($byEvent['updated']->newValues)->toHaveKey('status', 'published')
            ->and($byEvent['updated']->oldValues)->not->toHaveKey('title')
            ->and($byEvent['updated']->newValues)->not->toHaveKey('title');

        // Verify deleted record: pre-delete snapshot has deleted_at === null and strips excluded keys
        expect($byEvent['deleted']->oldValues)->toHaveKey('title', 'Widget A')
            ->and($byEvent['deleted']->oldValues['deleted_at'])->toBeNull()
            ->and($byEvent['deleted']->oldValues)->not->toHaveKey('internal_pin')
            ->and($byEvent['deleted']->oldValues)->not->toHaveKey('pin_hash')
            ->and($byEvent['deleted']->newValues)->toBe([]);

        // Verify restored record: previous deleted_at -> null PLUS dirty title change saved during restore()
        expect($byEvent['restored']->oldValues['deleted_at'] ?? null)->not->toBeNull()
            ->and($byEvent['restored']->newValues['deleted_at'])->toBeNull()
            ->and($byEvent['restored']->oldValues)->toHaveKey('title', 'Widget A')
            ->and($byEvent['restored']->newValues)->toHaveKey('title', 'Widget Restored');

        // Verify raw outbox payload and audit_trails never stored ANY secret
        $rawPayloads = $db->connection()->table('audit_outbox')->pluck('payload')->implode(' ');
        expect($rawPayloads)->not->toContain('9999')
            ->and($rawPayloads)->not->toContain('super-secret-hash')
            ->and($rawPayloads)->not->toContain('generic-hash-secret')
            ->and($rawPayloads)->not->toContain('json-nested-pass')
            ->and($rawPayloads)->not->toContain('json-nested-token')
            ->and($rawPayloads)->not->toContain('leakedAgentToken99')
            ->and($rawPayloads)->not->toContain('secretToken12345');
    } finally {
        @unlink($modelFile);
        @rmdir($tempModuleDir);
    }
})->skip(! extension_loaded('pdo_sqlite'), 'Requires ext-pdo_sqlite on the PHP runtime.');

it('enforces event allowlist, transaction rollback atomicity, and User module auditing when opted in', function (): void {
    $root = dirname(__DIR__, 2);

    // Opt in User module for ONLY `created` and `updated` (excluding `deleted`)
    $userManifest = ModuleManifest::fromArray([
        'name' => 'user',
        'version' => '1.0.0',
        'enabled' => true,
        'allow_audit_trail' => true,
        'audit_events' => ['created', 'updated'],
        'audit_exclude' => ['password', 'password_hash', 'remember_token'],
        'dependencies' => ['core', 'database', 'auth'],
        'providers' => [\App\Modules\User\UserServiceProvider::class],
        'routes' => $root . '/app/Modules/User/routes.php',
    ], $root . '/app/Modules/User');

    $app = bootAuditApp([
        $root . '/app/Modules/Health/module.php',
        $root . '/app/Modules/Auth/module.php',
        $userManifest,
        $root . '/app/Modules/AuditTrails/module.php',
    ]);

    $db = $app->container()->make(DatabaseManager::class);
    $users = $app->container()->make(UserService::class);

    // 1. Transaction rollback MUST roll back the audit_outbox row atomically too!
    try {
        $db->transaction(static function () use ($users): void {
            $users->create('Rolled Back', 'rollback@larapix.test', 'SecretPass123!');

            throw new RuntimeException('Simulated business failure');
        });
    } catch (RuntimeException) {
        // Expected
    }

    expect($db->connection()->table('users')->where('email', 'rollback@larapix.test')->exists())->toBeFalse()
        ->and($db->connection()->table('audit_outbox')->count())->toBe(0);

    // 2. Committed create + update are enqueued; delete is NOT in allowlist so ignored!
    $alice = $users->create('Alice Audit', 'alice-audit@larapix.test', 'SecretPass123!');
    $users->update($alice->id, name: 'Alice Renamed');
    $users->delete($alice->id);

    $events = $db->connection()->table('audit_outbox')->orderBy('id')->pluck('event')->all();
    expect($events)->toBe(['created', 'updated']);

    // Verify password hash never entered outbox
    $payloads = $db->connection()->table('audit_outbox')->pluck('payload')->implode(' ');
    expect($payloads)->not->toContain('SecretPass123!')
        ->and($payloads)->not->toContain('$2y$');

    // Process outbox and verify exact old/new on User update
    $summary = $app->container()->make(AuditOutboxProcessor::class)->processBatch();
    expect($summary['processed'])->toBe(2);

    $repo = $app->container()->make(AuditTrailRepository::class);
    $updates = $repo->paginate(['module' => 'user', 'event' => 'updated'])['items'];
    expect($updates)->toHaveCount(1)
        ->and($updates[0]->entityType)->toBe(UserModel::class)
        ->and($updates[0]->oldValues)->toHaveKey('name', 'Alice Audit')
        ->and($updates[0]->newValues)->toHaveKey('name', 'Alice Renamed');
})->skip(! extension_loaded('pdo_sqlite'), 'Requires ext-pdo_sqlite on the PHP runtime.');

it('handles worker retries, dead-letter inspection, crash recovery, idempotent duplicate prevention, and retention pruning', function (): void {
    $root = dirname(__DIR__, 2);
    $app = bootAuditApp([
        $root . '/app/Modules/Health/module.php',
        $root . '/app/Modules/Auth/module.php',
        $root . '/app/Modules/User/module.php',
        $root . '/app/Modules/AuditTrails/module.php',
    ], RuntimeMode::Console);

    $db = $app->container()->make(DatabaseManager::class);
    $conn = $db->connection();
    $tables = $app->container()->make(AuditTableResolver::class);
    $writer = $app->container()->make(AuditOutboxWriter::class);
    $processor = $app->container()->make(AuditOutboxProcessor::class);
    $repo = $app->container()->make(AuditTrailRepository::class);

    // 1. Retry + dead-letter failure on invalid JSON payload (max_attempts = 2)
    $now = time();
    $nowSql = gmdate('Y-m-d H:i:s', $now);
    $badOutboxId = (int) $conn->table('audit_outbox')->insertGetId([
        'event_id' => \Larapix\Core\Application\Uuid::generate(),
        'module' => 'billing',
        'entity_type' => 'App\\Modules\\Billing\\Invoice',
        'entity_id' => '55',
        'event' => 'created',
        'payload' => '{corrupt-json',
        'status' => 'pending',
        'attempts' => 0,
        'max_attempts' => 2,
        'available_at' => $nowSql,
        'created_at' => $nowSql,
        'updated_at' => $nowSql,
    ]);

    // Attempt 1 -> retried with backoff
    $r1 = $processor->processBatch(10, 'w1', $now);
    expect($r1['retried'])->toBe(1)->and($r1['failed'])->toBe(0);
    $after1 = $conn->table('audit_outbox')->where('id', $badOutboxId)->first();
    expect($after1->status)->toBe('pending')->and((int) $after1->attempts)->toBe(1);

    // Attempt 2 (after backoff) -> exhausted -> marked failed
    $r2 = $processor->processBatch(10, 'w1', $now + 120);
    expect($r2['failed'])->toBe(1);
    $after2 = $conn->table('audit_outbox')->where('id', $badOutboxId)->first();
    expect($after2->status)->toBe('failed')->and($after2->last_error)->not->toBeNull();

    // `audit:failed` inspects failed rows; `audit:retry --id=...` re-queues after fixing payload
    $failedTester = new CommandTester(new AuditFailedOutboxCommand($app->container()));
    expect($failedTester->execute([]))->toBe(Command::SUCCESS)
        ->and($failedTester->getDisplay())->toContain('billing');

    $conn->table('audit_outbox')->where('id', $badOutboxId)->update([
        'payload' => json_encode([
            'old_values' => [],
            'new_values' => ['total' => 500],
            'actor_type' => 'system',
            'actor_id' => null,
            'request_id' => null,
            'ip_address' => null,
            'user_agent' => null,
            'occurred_at' => $nowSql,
        ], JSON_THROW_ON_ERROR),
    ]);

    $retryTester = new CommandTester(new AuditRetryOutboxCommand($app->container()));
    expect($retryTester->execute(['--id' => (string) $badOutboxId]))->toBe(Command::SUCCESS);
    expect($processor->processBatch(10, 'w1', $now + 130)['processed'])->toBe(1);

    // 2. Crash recovery + duplicate/idempotency prevention (simulating worker crash AFTER inserting audit_trails)
    $crashEventId = $writer->enqueue(
        connection: $conn,
        module: 'orders',
        entityType: 'App\\Modules\\Orders\\Order',
        entityId: '777',
        event: 'updated',
        oldValues: ['status' => 'open'],
        newValues: ['status' => 'paid'],
        actorType: 'user',
        actorId: '7',
        requestId: '01950000-0000-7000-8000-000000000009',
        ipAddress: '127.0.0.1',
        userAgent: 'TestAgent',
        occurredAtTimestamp: $now,
    );

    // Simulate worker-dead claimed the row, wrote to audit_trails, and crashed BEFORE updating outbox to processed
    $staleLockSql = gmdate('Y-m-d H:i:s', $now - 600);
    $conn->table('audit_outbox')->where('event_id', $crashEventId)->update([
        'status' => 'processing',
        'attempts' => 1,
        'locked_at' => $staleLockSql,
        'locked_by' => 'crashed-worker',
    ]);
    $conn->table('audit_trails')->insert([
        'event_id' => $crashEventId,
        'module' => 'orders',
        'entity_type' => 'App\\Modules\\Orders\\Order',
        'entity_id' => '777',
        'event' => 'updated',
        'old_values' => '{"status":"open"}',
        'new_values' => '{"status":"paid"}',
        'actor_type' => 'user',
        'actor_id' => '7',
        'request_id' => '01950000-0000-7000-8000-000000000009',
        'ip_address' => '127.0.0.1',
        'user_agent' => 'TestAgent',
        'occurred_at' => $nowSql,
        'created_at' => $nowSql,
    ]);

    $recoveredSummary = $processor->processBatch(10, 'w-recovery', $now);
    expect($recoveredSummary['recovered'])->toBe(1)
        ->and($recoveredSummary['processed'])->toBe(1)
        ->and($conn->table('audit_trails')->where('event_id', $crashEventId)->count())->toBe(1)
        ->and($conn->table('audit_outbox')->where('event_id', $crashEventId)->value('status'))->toBe('processed');

    // 3. Retention & pruning removes old trails and old processed outbox rows, keeping recent & pending/failed rows
    $oldSql = gmdate('Y-m-d H:i:s', $now - (100 * 86400));
    $conn->table('audit_trails')->where('event_id', $crashEventId)->update(['occurred_at' => $oldSql]);
    $conn->table('audit_outbox')->where('event_id', $crashEventId)->update(['processed_at' => $oldSql]);

    // Add a pending outbox row that must NEVER be pruned
    $pendingId = $writer->enqueue($conn, 'orders', 'Order', '999', 'created', [], ['id' => 999], 'system', null, null, null, null, $now - (100 * 86400));

    $pruneTester = new CommandTester(new AuditPruneCommand($app->container()));
    expect($pruneTester->execute(['--days' => '30', '--outbox-days' => '7']))->toBe(Command::SUCCESS);

    expect($conn->table('audit_trails')->where('event_id', $crashEventId)->exists())->toBeFalse()
        ->and($conn->table('audit_outbox')->where('event_id', $crashEventId)->exists())->toBeFalse()
        ->and($conn->table('audit_outbox')->where('event_id', $pendingId)->exists())->toBeTrue()
        ->and($conn->table($tables->trailsTable($conn))->count())->toBe(1)
        ->and($repo->listFailedOutbox())->toBe([]);
})->skip(! extension_loaded('pdo_sqlite'), 'Requires ext-pdo_sqlite on the PHP runtime.');

it('protects audit history endpoints with audit_trails.read permission and enforces append-only access', function (): void {
    $root = dirname(__DIR__, 2);
    $app = bootAuditApp([
        $root . '/app/Modules/Health/module.php',
        $root . '/app/Modules/Auth/module.php',
        $root . '/app/Modules/User/module.php',
        $root . '/app/Modules/AuditTrails/module.php',
    ]);

    $kernel = $app->container()->make(HttpKernel::class);
    $users = $app->container()->make(UserService::class);
    $rbac = $app->container()->make(RbacRepositoryInterface::class);

    $admin = $users->create('Audit Admin', 'audit-admin@larapix.test', 'AdminSecret123!');
    $rbac->syncUserRoles($admin->id, ['admin']);
    $regular = $users->create('Regular User', 'regular-audit@larapix.test', 'UserSecret123!');

    // Seed one processed audit trail record
    $db = $app->container()->make(DatabaseManager::class);
    $app->container()->make(AuditOutboxWriter::class)->enqueue(
        connection: $db->connection(),
        module: 'user',
        entityType: UserModel::class,
        entityId: (string) $regular->id,
        event: 'created',
        oldValues: [],
        newValues: ['name' => 'Regular User'],
        actorType: 'user',
        actorId: (string) $admin->id,
        requestId: '01950000-0000-7000-8000-0000000000aa',
        ipAddress: '203.0.113.42',
        userAgent: 'TestBrowser',
    );
    $app->container()->make(AuditOutboxProcessor::class)->processBatch();

    // 1. Unauthenticated -> 401
    expect(auditSendJson($kernel, 'GET', '/api/v1/audit-trails')['status'])->toBe(401);

    // 2. Ordinary user without audit_trails.read -> 403 Forbidden
    $userLogin = auditSendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'regular-audit@larapix.test',
        'password' => 'UserSecret123!',
    ]);
    $userToken = (string) $userLogin['body']['data']['access_token'];
    expect(auditSendJson($kernel, 'GET', '/api/v1/audit-trails', [], $userToken)['status'])->toBe(403)
        ->and(auditSendJson($kernel, 'GET', '/api/v1/audit-trails/1', [], $userToken)['status'])->toBe(403);

    // 3. Admin with audit_trails.read -> 200 paginated & filtered + show
    $adminLogin = auditSendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'audit-admin@larapix.test',
        'password' => 'AdminSecret123!',
    ]);
    $adminToken = (string) $adminLogin['body']['data']['access_token'];

    $listRes = auditSendJson($kernel, 'GET', '/api/v1/audit-trails?module=user&event=created', [], $adminToken);
    expect($listRes['status'])->toBe(200)
        ->and($listRes['body']['data'])->toHaveCount(1)
        ->and($listRes['body']['data'][0]['module'])->toBe('user');

    $id = (int) $listRes['body']['data'][0]['id'];
    $showRes = auditSendJson($kernel, 'GET', '/api/v1/audit-trails/' . $id, [], $adminToken);
    expect($showRes['status'])->toBe(200)
        ->and($showRes['body']['data']['id'])->toBe($id);

    // 4. Append-only: no mutation or deletion endpoints exist (404/405)
    expect(auditSendJson($kernel, 'POST', '/api/v1/audit-trails', ['module' => 'x'], $adminToken)['status'])->toBeIn([404, 405])
        ->and(auditSendJson($kernel, 'PUT', '/api/v1/audit-trails/' . $id, ['module' => 'x'], $adminToken)['status'])->toBeIn([404, 405])
        ->and(auditSendJson($kernel, 'DELETE', '/api/v1/audit-trails/' . $id, [], $adminToken)['status'])->toBeIn([404, 405]);
})->skip(! extension_loaded('pdo_sqlite'), 'Requires ext-pdo_sqlite on the PHP runtime.');

it('strips global and nested sensitive attributes via AuditAttributeSanitizer', function (): void {
    $sanitizer = new AuditAttributeSanitizer(['password', 'remember_token', 'two_factor_secret']);

    $clean = $sanitizer->sanitizeAttributes([
        'name' => 'Jane',
        'password' => '$2y$12$secret',
        'remember_token' => 'tok',
        'two_factor_secret' => '2fa',
        'custom_api_key' => 'k123',
        'meta' => [
            'note' => 'Bearer abc.def.ghi',
            'nested_secret' => 'hidden',
            'safe' => 'ok',
        ],
    ], ['custom_excluded']);

    expect($clean)->toHaveKey('name', 'Jane')
        ->and($clean)->not->toHaveKey('password')
        ->and($clean)->not->toHaveKey('remember_token')
        ->and($clean)->not->toHaveKey('two_factor_secret')
        ->and($clean)->not->toHaveKey('custom_api_key')
        ->and($clean['meta']['note'])->toBe('Bearer [REDACTED]')
        ->and($clean['meta']['nested_secret'])->toBe('[REDACTED]')
        ->and($clean['meta']['safe'])->toBe('ok');

    // JSON-cast attributes are decoded and redacted recursively; plain text "{}" -> "[]" diffs are preserved
    $jsonClean = $sanitizer->sanitizeAttributes([
        'hash' => 'raw-hash-val',
        'otp_hash' => 'otp-hash-val',
        'payload_json' => '{"password":"p1","nested":{"token":"t1"},"ok":123}',
        'plain_text' => '{"password":"p2","ok":1}',
    ], jsonCastKeys: ['payload_json']);

    expect($jsonClean)->not->toHaveKey('hash')
        ->and($jsonClean)->not->toHaveKey('otp_hash')
        ->and($jsonClean['payload_json'])->toBe([
            'password' => '[REDACTED]',
            'nested' => ['token' => '[REDACTED]'],
            'ok' => 123,
        ])
        ->and($jsonClean['plain_text'])->toBe('{"password":"[REDACTED]","ok":1}')
        ->and($sanitizer->sanitizeText('Agent Bearer abc.def.ghi'))->toBe('Agent Bearer [REDACTED]');

    // Plain text "{}" -> "[]" MUST remain distinct strings and never collapse into an empty diff
    $plainDiff = $sanitizer->extractChangedPair(
        original: ['notes' => '{}'],
        changes: ['notes' => '[]'],
    );
    expect($plainDiff['old'])->toBe(['notes' => '{}'])
        ->and($plainDiff['new'])->toBe(['notes' => '[]']);

    // JSON-cast "{}" -> "[]" MUST also remain distinct (empty object vs empty array)
    $jsonDiff = $sanitizer->extractChangedPair(
        original: ['metadata' => '{}'],
        changes: ['metadata' => '[]'],
        jsonCastKeys: ['metadata'],
    );
    expect(json_encode($jsonDiff['old']['metadata']))->toBe('{}')
        ->and($jsonDiff['new']['metadata'])->toBe([]);
});

it('rejects non-transactional audited writes before SQL, recovers after failed restore, and rejects mismatched secondary connections', function (): void {
    $root = dirname(__DIR__, 2);
    $tempModuleDir = sys_get_temp_dir() . '/larapix-audit-tx-' . bin2hex(random_bytes(4));
    mkdir($tempModuleDir, 0750, true);
    $modelClass = 'LarapixAuditTxItem_' . bin2hex(random_bytes(4));
    $secondaryClass = 'LarapixAuditSecondaryItem_' . bin2hex(random_bytes(4));
    $modelFile = $tempModuleDir . '/Models.php';

    file_put_contents($modelFile, <<<PHP
<?php
declare(strict_types=1);
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class {$modelClass} extends Model
{
    use SoftDeletes;
    protected \$table = 'audit_tx_items';
    protected \$guarded = [];
}

final class {$secondaryClass} extends Model
{
    protected \$connection = 'secondary';
    protected \$table = 'audit_tx_items';
    protected \$guarded = [];
}
PHP);
    require_once $modelFile;

    try {
        $manifest = ModuleManifest::fromArray([
            'name' => 'ledger',
            'enabled' => true,
            'allow_audit_trail' => true,
            'audit_events' => ['created', 'updated', 'deleted', 'restored'],
        ], $tempModuleDir);

        $app = bootAuditApp([
            $root . '/app/Modules/Health/module.php',
            $root . '/app/Modules/Auth/module.php',
            $root . '/app/Modules/User/module.php',
            $root . '/app/Modules/AuditTrails/module.php',
            $manifest,
        ], RuntimeMode::Http, [
            'database.connections.secondary' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);

        $db = $app->container()->make(DatabaseManager::class);
        $db->schema()->create('audit_tx_items', static function (Blueprint $table): void {
            $table->id();
            $table->string('label');
            $table->softDeletes();
            $table->timestamps();
        });

        // 1. P1-2: Mutating an audited model outside a DB transaction fails BEFORE SQL executes (0 business + 0 outbox rows)
        /** @var \Illuminate\Database\Eloquent\Model $outside */
        $outside = new $modelClass();
        $outside->setAttribute('label', 'Must Not Persist');

        expect(static fn() => $outside->save())->toThrow(AuditTransactionRequiredException::class);
        expect($db->connection()->table('audit_tx_items')->count())->toBe(0)
            ->and($db->connection()->table('audit_outbox')->count())->toBe(0);

        // 2. P2-1: Failed restore() must NOT leave a stale WeakMap entry suppressing subsequent normal updates
        /** @var \Illuminate\Database\Eloquent\Model $item */
        $item = new $modelClass();
        $db->transaction(static function () use ($item): void {
            $item->setAttribute('label', 'Original');
            $item->save();
            $item->delete();
        });
        expect($db->connection()->table('audit_outbox')->count())->toBe(2);

        // Install a temporary SQLite trigger that aborts the restore UPDATE (deleted_at -> NULL)
        $db->connection()->statement(
            "CREATE TRIGGER fail_restore_once BEFORE UPDATE ON audit_tx_items WHEN NEW.deleted_at IS NULL BEGIN SELECT RAISE(ABORT, 'restore blocked'); END;",
        );

        $restoreFailed = false;
        try {
            $db->transaction(static function () use ($item): void {
                $item->restore();
            });
        } catch (Throwable) {
            $restoreFailed = true;
        }
        expect($restoreFailed)->toBeTrue();

        // Drop the trigger and perform a normal update on the SAME PHP model instance
        $db->connection()->statement('DROP TRIGGER fail_restore_once');
        $db->transaction(static function () use ($item): void {
            $item->setAttribute('label', 'Updated After Failed Restore');
            $item->save();
        });

        $events = $db->connection()->table('audit_outbox')->orderBy('id')->pluck('event')->all();
        expect($events)->toBe(['created', 'deleted', 'updated']);

        // 3. P2-4: Audited model bound to a secondary connection not matching AUDIT_DB_CONNECTION fails before SQL
        $db->connection('secondary')->getSchemaBuilder()->create('audit_tx_items', static function (Blueprint $table): void {
            $table->id();
            $table->string('label');
            $table->softDeletes();
            $table->timestamps();
        });

        /** @var \Illuminate\Database\Eloquent\Model $sec */
        $sec = new $secondaryClass();
        $sec->setAttribute('label', 'Wrong Connection');

        expect(static fn() => $db->transaction(static function () use ($sec): void {
            $sec->save();
        }, 'secondary'))->toThrow(RuntimeException::class, 'does not match audit connection');
        expect($db->connection('secondary')->table('audit_tx_items')->count())->toBe(0);
    } finally {
        @unlink($modelFile);
        @rmdir($tempModuleDir);
    }
})->skip(! extension_loaded('pdo_sqlite'), 'Requires ext-pdo_sqlite on the PHP runtime.');

it('enforces per-claim lease fencing against slow workers and retries non-duplicate SQL errors on delivery', function (): void {
    $root = dirname(__DIR__, 2);
    $app = bootAuditApp([
        $root . '/app/Modules/Health/module.php',
        $root . '/app/Modules/Auth/module.php',
        $root . '/app/Modules/User/module.php',
        $root . '/app/Modules/AuditTrails/module.php',
    ], RuntimeMode::Console);

    $db = $app->container()->make(DatabaseManager::class);
    $conn = $db->connection();
    $writer = $app->container()->make(AuditOutboxWriter::class);
    $processor = $app->container()->make(AuditOutboxProcessor::class);
    $now = time();

    // 1. P1-3: Slow worker loses lease to Worker B -> Worker A's late delivery (both success & failure paths) returns 'skipped'
    $eventId = $writer->enqueue($conn, 'orders', 'Order', '101', 'created', [], ['total' => 42], 'system', null, null, null, null, $now);

    $staleToken = 'slow-worker:01950000-0000-7000-8000-000000000001';
    $conn->table('audit_outbox')->where('event_id', $eventId)->update([
        'status' => 'processing',
        'attempts' => 1,
        'locked_at' => gmdate('Y-m-d H:i:s', $now - 600),
        'locked_by' => $staleToken,
    ]);
    $staleRow = $conn->table('audit_outbox')->where('event_id', $eventId)->first();
    expect($staleRow)->not->toBeNull();

    // Worker B recovers stale lease and completes processing
    $workerB = $processor->processBatch(10, 'worker-b', $now);
    expect($workerB['recovered'])->toBe(1)
        ->and($workerB['processed'])->toBe(1)
        ->and($conn->table('audit_outbox')->where('event_id', $eventId)->value('status'))->toBe('processed')
        ->and($conn->table('audit_trails')->where('event_id', $eventId)->count())->toBe(1);

    // Slow Worker A wakes up with valid payload -> MUST return 'skipped' and leave status='processed'
    expect($processor->deliverClaimedRow($staleRow, $staleToken, $now + 5))->toBe('skipped')
        ->and($conn->table('audit_outbox')->where('event_id', $eventId)->value('status'))->toBe('processed')
        ->and($conn->table('audit_trails')->where('event_id', $eventId)->count())->toBe(1);

    // Slow Worker A wakes up with failing/corrupt payload -> catch block MUST return 'skipped' and NOT overwrite status='processed'
    $corruptStaleRow = clone $staleRow;
    $corruptStaleRow->payload = '{corrupt-json';
    expect($processor->deliverClaimedRow($corruptStaleRow, $staleToken, $now + 6))->toBe('skipped')
        ->and($conn->table('audit_outbox')->where('event_id', $eventId)->value('status'))->toBe('processed');

    // Active (non-stale) lease must NEVER be reclaimed by recoverStaleLeases()
    $activeEventId = $writer->enqueue($conn, 'orders', 'Order', '102', 'created', [], ['total' => 99], 'system', null, null, null, null, $now);
    $conn->table('audit_outbox')->where('event_id', $activeEventId)->update([
        'status' => 'processing',
        'attempts' => 1,
        'locked_at' => gmdate('Y-m-d H:i:s', $now - 5),
        'locked_by' => 'active-worker:01950000-0000-7000-8000-000000000002',
    ]);
    expect($processor->recoverStaleLeases($now))->toBe(0)
        ->and($conn->table('audit_outbox')->where('event_id', $activeEventId)->value('status'))->toBe('processing');

    // 2. P2-5: Non-duplicate SQL error on audit_trails INSERT must fail & schedule retry (never silently succeed!)
    $errEventId = $writer->enqueue($conn, 'orders', 'Order', '103', 'created', [], ['total' => 10], 'system', null, null, null, null, $now);
    $conn->statement(
        "CREATE TRIGGER reject_trails_insert BEFORE INSERT ON audit_trails WHEN NEW.entity_id = '103' BEGIN SELECT RAISE(ABORT, 'simulated storage error'); END;",
    );

    $errSummary = $processor->processBatch(10, 'worker-c', $now);
    expect($errSummary['retried'])->toBe(1)
        ->and($errSummary['processed'])->toBe(0)
        ->and($conn->table('audit_trails')->where('event_id', $errEventId)->exists())->toBeFalse()
        ->and($conn->table('audit_outbox')->where('event_id', $errEventId)->value('status'))->toBe('pending');

    $conn->statement('DROP TRIGGER reject_trails_insert');
})->skip(! extension_loaded('pdo_sqlite'), 'Requires ext-pdo_sqlite on the PHP runtime.');

it('honors AUDIT_WORKER_BATCH_SIZE in audit:work and rejects non-positive retention days in audit:prune', function (): void {
    $root = dirname(__DIR__, 2);
    $app = bootAuditApp([
        $root . '/app/Modules/Health/module.php',
        $root . '/app/Modules/Auth/module.php',
        $root . '/app/Modules/User/module.php',
        $root . '/app/Modules/AuditTrails/module.php',
    ], RuntimeMode::Console, [
        'audit.worker.batch_size' => 1,
    ]);

    $db = $app->container()->make(DatabaseManager::class);
    $conn = $db->connection();
    $writer = $app->container()->make(AuditOutboxWriter::class);
    $repo = $app->container()->make(AuditTrailRepository::class);

    $writer->enqueue($conn, 'orders', 'Order', '201', 'created', [], ['n' => 1], 'system', null, null, null, null);
    $writer->enqueue($conn, 'orders', 'Order', '202', 'created', [], ['n' => 2], 'system', null, null, null, null);

    // P2-3: Omitting --batch MUST honor configured batch_size=1 (processing 1 row, leaving 1 pending)
    $workTester = new CommandTester(new AuditProcessOutboxCommand($app->container()));
    expect($workTester->execute(['--once' => true]))->toBe(Command::SUCCESS);
    expect($conn->table('audit_outbox')->where('status', 'processed')->count())->toBe(1)
        ->and($conn->table('audit_outbox')->where('status', 'pending')->count())->toBe(1);

    // Invalid --batch values are rejected
    expect($workTester->execute(['--once' => true, '--batch' => '0']))->toBe(Command::INVALID)
        ->and($workTester->execute(['--once' => true, '--batch' => '-5']))->toBe(Command::INVALID);

    // P2-6: Negative or zero retention days MUST be rejected and delete 0 rows!
    $pruneTester = new CommandTester(new AuditPruneCommand($app->container()));
    expect($pruneTester->execute(['--days' => '-1']))->toBe(Command::INVALID)
        ->and($pruneTester->execute(['--days' => '0']))->toBe(Command::INVALID)
        ->and($pruneTester->execute(['--outbox-days' => '-1']))->toBe(Command::INVALID)
        ->and($pruneTester->execute(['--outbox-days' => '0']))->toBe(Command::INVALID);

    expect($conn->table('audit_trails')->count())->toBe(1)
        ->and($conn->table('audit_outbox')->count())->toBe(2);

    expect(static fn() => $repo->prune(0, 7))->toThrow(InvalidArgumentException::class)
        ->and(static fn() => $repo->prune(30, -1))->toThrow(InvalidArgumentException::class);
})->skip(! extension_loaded('pdo_sqlite'), 'Requires ext-pdo_sqlite on the PHP runtime.');

it('blocks sensitive primary keys without auditEntityId, enforces transaction guard before halting observers, preserves text "{}" -> "[]" diffs, and recovers after saving-cancelled restore', function (): void {
    $root = dirname(__DIR__, 2);
    $tempModuleDir = sys_get_temp_dir() . '/larapix-audit-edge-' . bin2hex(random_bytes(4));
    mkdir($tempModuleDir, 0750, true);
    $suffix = bin2hex(random_bytes(4));
    $unsafePkClass = 'LarapixUnsafePk_' . $suffix;
    $safePkClass = 'LarapixSafePk_' . $suffix;
    $observerClass = 'LarapixHaltingObserverModel_' . $suffix;
    $modelFile = $tempModuleDir . '/EdgeModels.php';

    file_put_contents($modelFile, <<<PHP
<?php
declare(strict_types=1);
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class {$unsafePkClass} extends Model
{
    protected \$table = 'audit_secret_keys';
    protected \$primaryKey = 'api_token';
    public \$incrementing = false;
    protected \$keyType = 'string';
    protected \$guarded = [];
}

final class {$safePkClass} extends Model
{
    protected \$table = 'audit_secret_keys';
    protected \$primaryKey = 'api_token';
    public \$incrementing = false;
    protected \$keyType = 'string';
    protected \$guarded = [];

    public function auditEntityId(): string
    {
        return (string) \$this->getAttribute('public_ref');
    }
}

final class {$observerClass} extends Model
{
    use SoftDeletes;
    protected \$table = 'audit_edge_items';
    protected \$guarded = [];
}
PHP);
    require_once $modelFile;

    try {
        $manifest = ModuleManifest::fromArray([
            'name' => 'edge_cases',
            'enabled' => true,
            'allow_audit_trail' => true,
            'audit_events' => ['created', 'updated', 'deleted', 'restored'],
        ], $tempModuleDir);

        $app = bootAuditApp([
            $root . '/app/Modules/Health/module.php',
            $root . '/app/Modules/Auth/module.php',
            $root . '/app/Modules/User/module.php',
            $root . '/app/Modules/AuditTrails/module.php',
            $manifest,
        ]);

        $db = $app->container()->make(DatabaseManager::class);
        $db->schema()->create('audit_secret_keys', static function (Blueprint $table): void {
            $table->string('api_token')->primary();
            $table->string('public_ref');
            $table->string('label');
            $table->timestamps();
        });
        $db->schema()->create('audit_edge_items', static function (Blueprint $table): void {
            $table->id();
            $table->string('label');
            $table->text('notes')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        // 1. P1: Sensitive primary key without auditEntityId() fails BEFORE SQL executes
        /** @var \Illuminate\Database\Eloquent\Model $unsafe */
        $unsafe = new $unsafePkClass();
        $unsafe->setAttribute('api_token', 'raw-secret-pk-999');
        $unsafe->setAttribute('public_ref', 'ref-1');
        $unsafe->setAttribute('label', 'Unsafe');

        expect(static fn() => $db->transaction(static function () use ($unsafe): void {
            $unsafe->save();
        }))->toThrow(RuntimeException::class, 'auditEntityId');
        expect($db->connection()->table('audit_secret_keys')->count())->toBe(0)
            ->and($db->connection()->table('audit_outbox')->count())->toBe(0);

        // Model with safe auditEntityId() succeeds and NEVER leaks raw primary key secret into outbox/trails
        /** @var \Illuminate\Database\Eloquent\Model $safe */
        $safe = new $safePkClass();
        $db->transaction(static function () use ($safe): void {
            $safe->setAttribute('api_token', 'raw-secret-pk-777');
            $safe->setAttribute('public_ref', 'safe-ref-777');
            $safe->setAttribute('label', 'Safe');
            $safe->save();
        });

        $outboxRow = $db->connection()->table('audit_outbox')->first();
        expect($outboxRow)->not->toBeNull()
            ->and($outboxRow->entity_id)->toBe('safe-ref-777')
            ->and((string) $outboxRow->payload)->not->toContain('raw-secret-pk-777');

        // 2. P1: Model-specific observer returning `true` on `creating` MUST NOT bypass transaction guard
        $observerClass::creating(static fn(): bool => true);

        /** @var \Illuminate\Database\Eloquent\Model $outside */
        $outside = new $observerClass();
        $outside->setAttribute('label', 'Bypass Attempt');

        expect(static fn() => $outside->save())->toThrow(AuditTransactionRequiredException::class);
        expect($db->connection()->table('audit_edge_items')->count())->toBe(0);

        // Inside a transaction, creation succeeds cleanly even with the observer returning `true`
        /** @var \Illuminate\Database\Eloquent\Model $item */
        $item = new $observerClass();
        $db->transaction(static function () use ($item): void {
            $item->setAttribute('label', 'Initial');
            $item->setAttribute('notes', '{}');
            $item->save();
        });

        // 3. P2: Plain text "{}" -> "[]" change MUST be audited as an `updated` event
        $db->transaction(static function () use ($item): void {
            $item->setAttribute('notes', '[]');
            $item->save();
        });

        $app->container()->make(AuditOutboxProcessor::class)->processBatch();
        $repo = $app->container()->make(AuditTrailRepository::class);
        $updatedRecords = $repo->paginate(['module' => 'edge_cases', 'event' => 'updated'])['items'];
        expect($updatedRecords)->toHaveCount(1)
            ->and($updatedRecords[0]->oldValues)->toHaveKey('notes', '{}')
            ->and($updatedRecords[0]->newValues)->toHaveKey('notes', '[]');

        // 4. P2: Soft-delete, cancel restore() during `saving` (before `updating`), then save a normal update on SAME instance
        $item->refresh();
        $db->transaction(static function () use ($item): void {
            $item->delete();
        });

        $cancelNextSaving = true;
        $observerClass::saving(static function () use (&$cancelNextSaving): ?bool {
            if ($cancelNextSaving) {
                $cancelNextSaving = false;

                return false;
            }

            return null;
        });

        $restoredResult = $db->transaction(static fn(): bool => (bool) $item->restore());
        expect($restoredResult)->toBeFalse();

        // Subsequent save() on the SAME PHP instance must NOT be suppressed as a restore
        $db->transaction(static function () use ($item): void {
            $item->setAttribute('label', 'After Saving Cancel');
            $item->save();
        });

        $events = $db->connection()->table('audit_outbox')
            ->where('entity_type', $observerClass)
            ->orderBy('id')
            ->pluck('event')
            ->all();
        expect($events)->toBe(['created', 'updated', 'deleted', 'updated']);
    } finally {
        @unlink($modelFile);
        @rmdir($tempModuleDir);
    }
})->skip(! extension_loaded('pdo_sqlite'), 'Requires ext-pdo_sqlite on the PHP runtime.');

it('supports AUDIT_DB_CONNECTION=secondary end-to-end across migrations, default-alias enforcement, capture, and worker delivery', function (): void {
    $root = dirname(__DIR__, 2);
    $tempModuleDir = sys_get_temp_dir() . '/larapix-audit-sec-' . bin2hex(random_bytes(4));
    mkdir($tempModuleDir, 0750, true);
    $suffix = bin2hex(random_bytes(4));
    $primaryModelClass = 'LarapixPrimaryConnModel_' . $suffix;
    $secondaryModelClass = 'LarapixSecondaryConnModel_' . $suffix;
    $modelFile = $tempModuleDir . '/ConnModels.php';

    file_put_contents($modelFile, <<<PHP
<?php
declare(strict_types=1);
use Illuminate\Database\Eloquent\Model;

final class {$primaryModelClass} extends Model
{
    protected \$table = 'audit_conn_items';
    protected \$guarded = [];
}

final class {$secondaryModelClass} extends Model
{
    protected \$connection = 'secondary';
    protected \$table = 'audit_conn_items';
    protected \$guarded = [];
}
PHP);
    require_once $modelFile;

    try {
        $manifest = ModuleManifest::fromArray([
            'name' => 'secondary_audit',
            'enabled' => true,
            'allow_audit_trail' => true,
            'audit_events' => ['created'],
        ], $tempModuleDir);

        $app = bootAuditApp([
            $root . '/app/Modules/Health/module.php',
            $root . '/app/Modules/Auth/module.php',
            $root . '/app/Modules/User/module.php',
            $root . '/app/Modules/AuditTrails/module.php',
            $manifest,
        ], RuntimeMode::Console, [
            'database.connections.secondary' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'audit.connection' => 'secondary',
        ]);

        $db = $app->container()->make(DatabaseManager::class);

        // 1. Audit migration created tables on `secondary`, NOT on the primary `sqlite` database!
        expect($db->connection('secondary')->getSchemaBuilder()->hasTable('audit_outbox'))->toBeTrue()
            ->and($db->connection('secondary')->getSchemaBuilder()->hasTable('audit_trails'))->toBeTrue()
            ->and($db->connection()->getSchemaBuilder()->hasTable('audit_outbox'))->toBeFalse()
            ->and($db->connection()->getSchemaBuilder()->hasTable('audit_trails'))->toBeFalse();

        // Create business tables on both connections
        foreach ([null, 'secondary'] as $connName) {
            $db->connection($connName)->getSchemaBuilder()->create('audit_conn_items', static function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->timestamps();
            });
        }

        // 2. Model using default connection (alias `default`) MUST be rejected before SQL when AUDIT_DB_CONNECTION=secondary
        /** @var \Illuminate\Database\Eloquent\Model $primaryItem */
        $primaryItem = new $primaryModelClass();
        $primaryItem->setAttribute('name', 'Primary Should Fail');

        expect(static fn() => $db->transaction(static function () use ($primaryItem): void {
            $primaryItem->save();
        }))->toThrow(RuntimeException::class, 'does not match audit connection "secondary"');
        expect($db->connection()->table('audit_conn_items')->count())->toBe(0);

        // 3. Model using `secondary` connection writes business row + outbox row atomically to `secondary`
        /** @var \Illuminate\Database\Eloquent\Model $secondaryItem */
        $secondaryItem = new $secondaryModelClass();
        $db->transaction(static function () use ($secondaryItem): void {
            $secondaryItem->setAttribute('name', 'Secondary Audited');
            $secondaryItem->save();
        }, 'secondary');

        expect($db->connection('secondary')->table('audit_outbox')->where('status', 'pending')->count())->toBe(1);

        // 4. Worker configured with AUDIT_DB_CONNECTION=secondary delivers into `secondary.audit_trails`
        $summary = $app->container()->make(AuditOutboxProcessor::class)->processBatch();
        expect($summary['processed'])->toBe(1)
            ->and($db->connection('secondary')->table('audit_trails')->count())->toBe(1);

        // 5. Rolling back the audit migration drops tables cleanly from `secondary`
        $app->container()->make(MigrationRunner::class)->rollback(1);
        expect($db->connection('secondary')->getSchemaBuilder()->hasTable('audit_outbox'))->toBeFalse()
            ->and($db->connection('secondary')->getSchemaBuilder()->hasTable('audit_trails'))->toBeFalse();
    } finally {
        @unlink($modelFile);
        @rmdir($tempModuleDir);
    }
})->skip(! extension_loaded('pdo_sqlite'), 'Requires ext-pdo_sqlite on the PHP runtime.');
