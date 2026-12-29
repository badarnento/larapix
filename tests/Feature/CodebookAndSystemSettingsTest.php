<?php

declare(strict_types=1);

use App\Modules\AuditTrails\AuditOutboxProcessor;
use App\Modules\AuditTrails\AuditTrailRepository;
use App\Modules\Auth\RbacRepositoryInterface;
use App\Modules\Codebook\CodebookCache;
use App\Modules\Codebook\CodebookRepository;
use App\Modules\Codebook\CodebookService;
use App\Modules\Codebook\Commands\CodebookCacheClearCommand;
use App\Modules\SystemSettings\Commands\SettingsCacheClearCommand;
use App\Modules\SystemSettings\Commands\SettingsGetCommand;
use App\Modules\SystemSettings\Commands\SettingsSetCommand;
use App\Modules\SystemSettings\SystemSettingRecord;
use App\Modules\SystemSettings\SystemSettingsCache;
use App\Modules\SystemSettings\SystemSettingsException;
use App\Modules\SystemSettings\SystemSettingsRepository;
use App\Modules\SystemSettings\SystemSettingsService;
use App\Modules\SystemSettings\SystemSettingType;
use App\Modules\User\UserService;
use Larapix\Core\Application\Application;
use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Contracts\ApplicationInterface;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Contracts\EncrypterInterface;
use Larapix\Core\Contracts\ServiceProviderInterface;
use Larapix\Core\Database\DatabaseManager;
use Larapix\Core\Database\MigrationRunner;
use Larapix\Core\Http\HttpKernel;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\RequestContext;
use Larapix\Core\Module\ModuleManifest;
use Larapix\Core\Services\CacheManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Boots an isolated SQLite-backed Larapix app with configurable Codebook / SystemSettings toggles.
 *
 * @param  array<string, mixed>  $configOverrides
 */
function bootOptionalModulesApp(
    bool $enableCodebook,
    bool $enableSettings,
    string $sqlitePath = ':memory:',
    ?string $cacheDir = null,
    array $configOverrides = [],
    RuntimeMode $mode = RuntimeMode::Http,
    bool $runMigrations = true,
): Application {
    $root = dirname(__DIR__, 2);
    /** @var list<class-string<ServiceProviderInterface>|ServiceProviderInterface> $providers */
    $providers = require $root . '/bootstrap/providers.php';

    $overrides = [
        'app.key' => 'base64:' . base64_encode(str_repeat('K', 32)),
        'database.default' => 'sqlite',
        'database.connections.sqlite' => [
            'driver' => 'sqlite',
            'database' => $sqlitePath,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ],
        ...$configOverrides,
    ];

    if ($cacheDir !== null) {
        $overrides['cache.default'] = 'file';
        $overrides['cache.stores.file'] = [
            'driver' => 'file',
            'path' => $cacheDir,
        ];
    }

    $providers[] = new class ($overrides) implements ServiceProviderInterface {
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

    /** @var list<class-string<\Larapix\Core\Extension\ExtensionInterface>|\Larapix\Core\Extension\ExtensionInterface> $extensions */
    $extensions = require $root . '/bootstrap/extensions.php';

    $codebookManifestData = require $root . '/app/Modules/Codebook/module.php';
    $codebookManifestData['enabled'] = $enableCodebook;

    $settingsManifestData = require $root . '/app/Modules/SystemSettings/module.php';
    $settingsManifestData['enabled'] = $enableSettings;

    $manifests = [
        $root . '/app/Modules/Health/module.php',
        $root . '/app/Modules/Auth/module.php',
        $root . '/app/Modules/User/module.php',
        $root . '/app/Modules/AuditTrails/module.php',
        ModuleManifest::fromArray($codebookManifestData, $root . '/app/Modules/Codebook'),
        ModuleManifest::fromArray($settingsManifestData, $root . '/app/Modules/SystemSettings'),
    ];

    $app = new Application($root);
    $app->withoutEnvLoading()
        ->withProviders($providers)
        ->withExtensions($extensions)
        ->withModules($manifests)
        ->boot($mode);

    if ($runMigrations) {
        $app->container()->make(MigrationRunner::class)->migrate();
        $app->container()->make(RbacRepositoryInterface::class)->seedDefaults();
    }

    return $app;
}

/**
 * @param  array<string, mixed>  $payload
 * @return array{status: int, body: mixed}
 */
function sysModSendJson(
    HttpKernel $kernel,
    string $method,
    string $uri,
    array $payload = [],
    ?string $bearer = null,
): array {
    $server = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_ORIGIN' => 'http://127.0.0.1:8400',
        'REMOTE_ADDR' => '198.51.100.55',
        'HTTP_USER_AGENT' => 'LarapixSystemModulesTest/1.0',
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

it('ships Codebook and SystemSettings disabled by default, runs migrations only when enabled, and preserves data when disabled', function (): void {
    $root = dirname(__DIR__, 2);

    // 1. Default manifests in repository MUST be disabled when env flags are unset
    $prevCb = getenv('MODULE_CODEBOOK_ENABLED');
    $prevSs = getenv('MODULE_SYSTEM_SETTINGS_ENABLED');
    putenv('MODULE_CODEBOOK_ENABLED');
    putenv('MODULE_SYSTEM_SETTINGS_ENABLED');
    unset($_ENV['MODULE_CODEBOOK_ENABLED'], $_SERVER['MODULE_CODEBOOK_ENABLED']);
    unset($_ENV['MODULE_SYSTEM_SETTINGS_ENABLED'], $_SERVER['MODULE_SYSTEM_SETTINGS_ENABLED']);

    try {
        $cbDefault = require $root . '/app/Modules/Codebook/module.php';
        $ssDefault = require $root . '/app/Modules/SystemSettings/module.php';
        expect($cbDefault['enabled'])->toBeFalse()
            ->and($ssDefault['enabled'])->toBeFalse();
    } finally {
        if ($prevCb !== false) {
            putenv('MODULE_CODEBOOK_ENABLED=' . $prevCb);
            $_ENV['MODULE_CODEBOOK_ENABLED'] = $prevCb;
        }
        if ($prevSs !== false) {
            putenv('MODULE_SYSTEM_SETTINGS_ENABLED=' . $prevSs);
            $_ENV['MODULE_SYSTEM_SETTINGS_ENABLED'] = $prevSs;
        }
    }

    // 2. Both disabled: MigrationRunner does NOT create codebook or system_settings tables; routes return 404
    $tmpDb = sys_get_temp_dir() . '/larapix-opt-mod-' . bin2hex(random_bytes(4)) . '.sqlite';
    touch($tmpDb);

    try {
        $disabledApp = bootOptionalModulesApp(false, false, $tmpDb);
        $db = $disabledApp->container()->make(DatabaseManager::class);

        expect($disabledApp->modules()->isEnabled('codebook'))->toBeFalse()
            ->and($disabledApp->modules()->isEnabled('system_settings'))->toBeFalse()
            ->and($db->schema()->hasTable('codebook_sets'))->toBeFalse()
            ->and($db->schema()->hasTable('codebook_items'))->toBeFalse()
            ->and($db->schema()->hasTable('system_settings'))->toBeFalse();

        $kernel = $disabledApp->container()->make(HttpKernel::class);
        expect(sysModSendJson($kernel, 'GET', '/api/v1/codebook/sets')['status'])->toBe(404)
            ->and(sysModSendJson($kernel, 'GET', '/api/v1/settings/public')['status'])->toBe(404);

        // 3. Enable ONLY Codebook: only codebook tables are created; system_settings stays absent!
        $codebookOnlyApp = bootOptionalModulesApp(true, false, $tmpDb);
        $cbDb = $codebookOnlyApp->container()->make(DatabaseManager::class);
        expect($cbDb->schema()->hasTable('codebook_sets'))->toBeTrue()
            ->and($cbDb->schema()->hasTable('codebook_items'))->toBeTrue()
            ->and($cbDb->schema()->hasTable('system_settings'))->toBeFalse();

        $codebookOnlyApp->container()->make(CodebookService::class)->createSet('order_status', 'Order Status');

        // 4. Disable Codebook and enable ONLY SystemSettings: codebook table & data MUST remain intact!
        $settingsOnlyApp = bootOptionalModulesApp(false, true, $tmpDb);
        $ssDb = $settingsOnlyApp->container()->make(DatabaseManager::class);

        expect($ssDb->schema()->hasTable('codebook_sets'))->toBeTrue()
            ->and($ssDb->connection()->table('codebook_sets')->where('code', 'order_status')->exists())->toBeTrue()
            ->and($ssDb->schema()->hasTable('system_settings'))->toBeTrue();

        $settingsOnlyApp->container()->make(SystemSettingsService::class)->set('app', 'site_title', 'Larapix Portal', isPublic: true);

        // 5. Disable BOTH again: both tables and their data MUST remain preserved!
        $reDisabledApp = bootOptionalModulesApp(false, false, $tmpDb);
        $finalDb = $reDisabledApp->container()->make(DatabaseManager::class);
        expect($finalDb->connection()->table('codebook_sets')->where('code', 'order_status')->exists())->toBeTrue()
            ->and($finalDb->connection()->table('system_settings')->where('key', 'site_title')->exists())->toBeTrue();
    } finally {
        @unlink($tmpDb);
    }
})->skip(! extension_loaded('pdo_sqlite'), 'Requires ext-pdo_sqlite on the PHP runtime.');

it('provides Codebook CRUD, lookup ordering, caching, cross-worker invalidation, RBAC protection, CLI, and AuditTrails integration', function (): void {
    $cacheDir = sys_get_temp_dir() . '/larapix-cb-cache-' . bin2hex(random_bytes(4));
    mkdir($cacheDir, 0750, true);

    try {
        $app = bootOptionalModulesApp(true, false, ':memory:', $cacheDir);
        $kernel = $app->container()->make(HttpKernel::class);
        $users = $app->container()->make(UserService::class);
        $rbac = $app->container()->make(RbacRepositoryInterface::class);

        $admin = $users->create('CB Admin', 'cb-admin@larapix.test', 'AdminSecret123!');
        $rbac->syncUserRoles($admin->id, ['admin']);
        $regular = $users->create('CB User', 'cb-user@larapix.test', 'UserSecret123!');

        $adminToken = (string) sysModSendJson($kernel, 'POST', '/api/v1/auth/login', [
            'email' => 'cb-admin@larapix.test',
            'password' => 'AdminSecret123!',
        ])['body']['data']['access_token'];

        $userToken = (string) sysModSendJson($kernel, 'POST', '/api/v1/auth/login', [
            'email' => 'cb-user@larapix.test',
            'password' => 'UserSecret123!',
        ])['body']['data']['access_token'];

        // 1. RBAC: unauthenticated -> 401; standard user -> 403
        expect(sysModSendJson($kernel, 'GET', '/api/v1/codebook/sets')['status'])->toBe(401)
            ->and(sysModSendJson($kernel, 'GET', '/api/v1/codebook/sets', [], $userToken)['status'])->toBe(403)
            ->and(sysModSendJson($kernel, 'POST', '/api/v1/codebook/sets', ['code' => 'x', 'name' => 'X'], $userToken)['status'])->toBe(403);

        // 2. Admin creates set + items with sort_order, active/inactive, and JSON metadata
        $createSet = sysModSendJson($kernel, 'POST', '/api/v1/codebook/sets', [
            'code' => 'order_status',
            'name' => 'Order Statuses',
            'description' => 'Lifecycle states for orders',
            'metadata' => ['domain' => 'commerce'],
        ], $adminToken);
        expect($createSet['status'])->toBe(201)
            ->and($createSet['body']['data']['code'])->toBe('order_status');

        // Duplicate set code -> 409 Conflict
        expect(sysModSendJson($kernel, 'POST', '/api/v1/codebook/sets', [
            'code' => 'order_status',
            'name' => 'Duplicate',
        ], $adminToken)['status'])->toBe(409);

        expect(sysModSendJson($kernel, 'POST', '/api/v1/codebook/sets/order_status/items', [
            'code' => 'paid',
            'label' => 'Paid',
            'sort_order' => 20,
            'metadata' => ['badge' => 'green'],
        ], $adminToken)['status'])->toBe(201);

        expect(sysModSendJson($kernel, 'POST', '/api/v1/codebook/sets/order_status/items', [
            'code' => 'pending',
            'label' => 'Pending Payment',
            'sort_order' => 10,
        ], $adminToken)['status'])->toBe(201);

        expect(sysModSendJson($kernel, 'POST', '/api/v1/codebook/sets/order_status/items', [
            'code' => 'legacy',
            'label' => 'Legacy',
            'sort_order' => 5,
            'is_active' => false,
        ], $adminToken)['status'])->toBe(201);

        // Duplicate item code within same set -> 409 Conflict
        expect(sysModSendJson($kernel, 'POST', '/api/v1/codebook/sets/order_status/items', [
            'code' => 'paid',
            'label' => 'Duplicate Paid',
        ], $adminToken)['status'])->toBe(409);

        // 3. Cached lookup returns active items ordered by sort_order ASC, code ASC
        $activeLookup = sysModSendJson($kernel, 'GET', '/api/v1/codebook/sets/order_status/items', [], $adminToken);
        expect($activeLookup['status'])->toBe(200)
            ->and(array_column($activeLookup['body']['data'], 'code'))->toBe(['pending', 'paid']);

        $allLookup = sysModSendJson($kernel, 'GET', '/api/v1/codebook/sets/order_status/items?include_inactive=true', [], $adminToken);
        expect(array_column($allLookup['body']['data'], 'code'))->toBe(['legacy', 'pending', 'paid']);

        // 4. Cross-worker cache propagation: simulate Worker B with a separate CacheManager/CodebookService pointing at the same file cache dir
        $workerBCacheManager = new CacheManager($app->config(), dirname(__DIR__, 2));
        $workerBService = new CodebookService(
            repository: $app->container()->make(CodebookRepository::class),
            cache: new CodebookCache($workerBCacheManager),
            database: $app->container()->make(DatabaseManager::class),
        );
        expect($workerBService->lookupItem('order_status', 'paid')->label)->toBe('Paid');

        // Worker A updates item label via HTTP -> Worker B immediately sees updated value (no stale cache!)
        expect(sysModSendJson($kernel, 'PUT', '/api/v1/codebook/sets/order_status/items/paid', [
            'label' => 'Paid & Settled',
        ], $adminToken)['status'])->toBe(200);
        expect($workerBService->lookupItem('order_status', 'paid')->label)->toBe('Paid & Settled');

        // CLI cache clear command succeeds cleanly
        $cmdTester = new CommandTester(new CodebookCacheClearCommand($app->container()));
        expect($cmdTester->execute(['--set' => 'order_status']))->toBe(Command::SUCCESS)
            ->and($cmdTester->execute([]))->toBe(Command::SUCCESS);

        // 5. Delete item + verify AuditTrails captured created/updated/deleted events automatically
        expect(sysModSendJson($kernel, 'DELETE', '/api/v1/codebook/sets/order_status/items/legacy', [], $adminToken)['status'])->toBe(200);

        $app->container()->make(AuditOutboxProcessor::class)->processBatch();
        $auditRepo = $app->container()->make(AuditTrailRepository::class);
        $auditRecords = $auditRepo->paginate(['module' => 'codebook'], limit: 50, offset: 0)['items'];
        $events = array_map(static fn($r): string => $r->event, $auditRecords);

        expect($auditRecords)->not->toBeEmpty()
            ->and($events)->toContain('created', 'updated', 'deleted');
    } finally {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($cacheDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($cacheDir);
    }
})->skip(! extension_loaded('pdo_sqlite'), 'Requires ext-pdo_sqlite on the PHP runtime.');

it('provides SystemSettings typing, encryption, bootstrap-secret blocklist, public isolation, cross-worker cache invalidation, CLI, and redacted AuditTrails', function (): void {
    $cacheDir = sys_get_temp_dir() . '/larapix-ss-cache-' . bin2hex(random_bytes(4));
    mkdir($cacheDir, 0750, true);

    try {
        $app = bootOptionalModulesApp(false, true, ':memory:', $cacheDir);
        $kernel = $app->container()->make(HttpKernel::class);
        $users = $app->container()->make(UserService::class);
        $rbac = $app->container()->make(RbacRepositoryInterface::class);
        $db = $app->container()->make(DatabaseManager::class);
        $service = $app->container()->make(SystemSettingsService::class);

        $admin = $users->create('SS Admin', 'ss-admin@larapix.test', 'AdminSecret123!');
        $rbac->syncUserRoles($admin->id, ['admin']);
        $regular = $users->create('SS User', 'ss-user@larapix.test', 'UserSecret123!');

        $adminToken = (string) sysModSendJson($kernel, 'POST', '/api/v1/auth/login', [
            'email' => 'ss-admin@larapix.test',
            'password' => 'AdminSecret123!',
        ])['body']['data']['access_token'];

        $userToken = (string) sysModSendJson($kernel, 'POST', '/api/v1/auth/login', [
            'email' => 'ss-user@larapix.test',
            'password' => 'UserSecret123!',
        ])['body']['data']['access_token'];

        // 1. RBAC: unauthenticated -> 401 on admin routes; standard user -> 403
        expect(sysModSendJson($kernel, 'GET', '/api/v1/settings')['status'])->toBe(401)
            ->and(sysModSendJson($kernel, 'GET', '/api/v1/settings', [], $userToken)['status'])->toBe(403)
            ->and(sysModSendJson($kernel, 'PUT', '/api/v1/settings/app/name', ['value' => 'X', 'value_type' => 'string'], $userToken)['status'])->toBe(403);

        // 2. Bootstrap/infrastructure secrets MUST be rejected fail-closed (422)
        foreach ([['app', 'app_key'], ['jwt', 'secret'], ['db', 'password'], ['redis', 'password'], ['security', 'jwt_secret']] as [$grp, $k]) {
            expect(sysModSendJson($kernel, 'PUT', "/api/v1/settings/{$grp}/{$k}", [
                'value' => 'forbidden',
                'value_type' => 'string',
            ], $adminToken)['status'])->toBe(422);
        }

        // 3. Encrypted setting CANNOT be marked public (422)
        expect(sysModSendJson($kernel, 'PUT', '/api/v1/settings/notifications/webhook_token', [
            'value' => 'whsec_123',
            'value_type' => 'string',
            'is_public' => true,
            'is_encrypted' => true,
        ], $adminToken)['status'])->toBe(422);

        // 4. Strict value-type validation rejects mismatched payloads (422)
        expect(sysModSendJson($kernel, 'PUT', '/api/v1/settings/limits/max_items', [
            'value' => 'not-an-integer',
            'value_type' => 'integer',
        ], $adminToken)['status'])->toBe(422);

        expect(sysModSendJson($kernel, 'PUT', '/api/v1/settings/features/beta', [
            'value' => 'yes',
            'value_type' => 'boolean',
        ], $adminToken)['status'])->toBe(422);

        expect(sysModSendJson($kernel, 'PUT', '/api/v1/settings/ui/theme', [
            'value' => 'not-json-array',
            'value_type' => 'json',
        ], $adminToken)['status'])->toBe(422);

        // 5. Save public, private, and encrypted typed settings
        $pubRes = sysModSendJson($kernel, 'PUT', '/api/v1/settings/app/maintenance_mode', [
            'value' => false,
            'value_type' => 'boolean',
            'description' => 'Toggle maintenance banner',
            'is_public' => true,
        ], $adminToken);
        expect($pubRes['status'])->toBe(200)
            ->and($pubRes['body']['data']['value'])->toBeFalse()
            ->and($pubRes['body']['data']['updated_by'])->toBe((string) $admin->id);

        expect(sysModSendJson($kernel, 'PUT', '/api/v1/settings/limits/max_upload_mb', [
            'value' => 25,
            'value_type' => 'integer',
            'is_public' => false,
        ], $adminToken)['status'])->toBe(200);

        $encRes = sysModSendJson($kernel, 'PUT', '/api/v1/settings/billing/webhook_signing_key', [
            'value' => 'whsec_super_secret_v1',
            'value_type' => 'string',
            'is_public' => false,
            'is_encrypted' => true,
        ], $adminToken);
        expect($encRes['status'])->toBe(200)
            ->and($encRes['body']['data']['value'])->toBe(SystemSettingRecord::MASKED_VALUE)
            ->and($encRes['body']['data']['is_encrypted'])->toBeTrue();

        // Rotate encrypted secret (revision 1 -> 2)
        $rotRes = sysModSendJson($kernel, 'PUT', '/api/v1/settings/billing/webhook_signing_key', [
            'value' => 'whsec_super_secret_v2',
            'value_type' => 'string',
            'is_public' => false,
            'is_encrypted' => true,
        ], $adminToken);
        expect($rotRes['status'])->toBe(200)
            ->and($rotRes['body']['data']['revision'])->toBe(2)
            ->and($rotRes['body']['data']['value'])->toBe(SystemSettingRecord::MASKED_VALUE);

        // Verify DB row stores ciphertext ONLY (value IS NULL, encrypted_value != plaintext)
        $rawRow = $db->connection()->table('system_settings')
            ->where('group', 'billing')
            ->where('key', 'webhook_signing_key')
            ->first();
        expect($rawRow->value)->toBeNull()
            ->and((string) $rawRow->encrypted_value)->not->toBe('')
            ->and((string) $rawRow->encrypted_value)->not->toContain('whsec_super_secret_v2');

        // Internal service decrypts on demand; cache files on disk NEVER contain plaintext secret!
        expect($service->get('billing', 'webhook_signing_key'))->toBe('whsec_super_secret_v2');

        $cacheDump = '';
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cacheDir, FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile()) {
                $cacheDump .= (string) file_get_contents($f->getPathname());
            }
        }
        expect($cacheDump)->not->toContain('whsec_super_secret_v2');

        // 6. Public endpoint exposes ONLY public non-encrypted settings (NEVER private or encrypted!)
        $publicList = sysModSendJson($kernel, 'GET', '/api/v1/settings/public');
        expect($publicList['status'])->toBe(200)
            ->and($publicList['body']['data'])->toHaveCount(1)
            ->and($publicList['body']['data'][0]['key'])->toBe('maintenance_mode')
            ->and($publicList['body']['data'][0]['value'])->toBeFalse();

        // 7. Cross-worker invalidation: Worker B reads cached public setting, Worker A flips it, Worker B sees new value immediately!
        $workerBCacheManager = new CacheManager($app->config(), dirname(__DIR__, 2));
        $workerBService = new SystemSettingsService(
            repository: $app->container()->make(SystemSettingsRepository::class),
            cache: new SystemSettingsCache($workerBCacheManager),
            encrypter: $app->container()->make(EncrypterInterface::class),
            database: $db,
            context: new RequestContext(),
        );
        expect($workerBService->get('app', 'maintenance_mode'))->toBeFalse();

        expect(sysModSendJson($kernel, 'PUT', '/api/v1/settings/app/maintenance_mode', [
            'value' => true,
            'value_type' => 'boolean',
            'is_public' => true,
        ], $adminToken)['status'])->toBe(200);
        expect($workerBService->get('app', 'maintenance_mode'))->toBeTrue();

        // 8. CLI commands: settings:set, settings:get (masked vs --decrypt), settings:cache-clear
        $setCmd = new CommandTester(new SettingsSetCommand($app->container()));
        expect($setCmd->execute([
            'group' => 'pricing',
            'key' => 'tax_rate',
            'value' => '0.11',
            '--type' => 'float',
            '--public' => true,
        ]))->toBe(Command::SUCCESS);
        expect($service->get('pricing', 'tax_rate'))->toBe(0.11);

        $getCmd = new CommandTester(new SettingsGetCommand($app->container()));
        expect($getCmd->execute(['group' => 'billing', 'key' => 'webhook_signing_key']))->toBe(Command::SUCCESS)
            ->and($getCmd->getDisplay())->toContain(SystemSettingRecord::MASKED_VALUE)
            ->and($getCmd->getDisplay())->not->toContain('whsec_super_secret_v2');

        expect($getCmd->execute(['group' => 'billing', 'key' => 'webhook_signing_key', '--decrypt' => true]))->toBe(Command::SUCCESS)
            ->and($getCmd->getDisplay())->toContain('whsec_super_secret_v2');

        $clearCmd = new CommandTester(new SettingsCacheClearCommand($app->container()));
        expect($clearCmd->execute([]))->toBe(Command::SUCCESS);

        // 9. AuditTrails captured all administrative changes including encrypted rotation WITHOUT leaking plaintext or ciphertext!
        $app->container()->make(AuditOutboxProcessor::class)->processBatch();
        $outboxDump = $db->connection()->table('audit_outbox')->pluck('payload')->implode(' ');
        expect($outboxDump)->not->toContain('whsec_super_secret_v1')
            ->and($outboxDump)->not->toContain('whsec_super_secret_v2')
            ->and($outboxDump)->not->toContain((string) $rawRow->encrypted_value);

        $auditRepo = $app->container()->make(AuditTrailRepository::class);
        $settingsTrails = $auditRepo->paginate(['module' => 'system_settings'], limit: 50, offset: 0)['items'];
        $trailEvents = array_map(static fn($r): string => $r->event, $settingsTrails);
        expect($trailEvents)->toContain('created', 'updated');

        // Verify encrypted setting rotation recorded revision 1 -> 2 in audit_trails
        $rotationTrail = array_values(array_filter(
            $settingsTrails,
            static fn($r): bool => $r->event === 'updated' && ($r->newValues['revision'] ?? null) === 2 && ($r->oldValues['revision'] ?? null) === 1,
        ));
        expect($rotationTrail)->not->toBeEmpty();
    } finally {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($cacheDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($cacheDir);
    }
})->skip(! extension_loaded('pdo_sqlite'), 'Requires ext-pdo_sqlite on the PHP runtime.');

it('validates all SystemSettingType variants strictly', function (): void {
    expect(SystemSettingType::String->validateAndSerialize('hello'))->toBe('hello')
        ->and(SystemSettingType::String->validateAndSerialize(null))->toBeNull()
        ->and(SystemSettingType::Integer->validateAndSerialize(42))->toBe('42')
        ->and(SystemSettingType::Integer->deserialize('42'))->toBe(42)
        ->and(SystemSettingType::Float->validateAndSerialize(1.2345678901234567))->toBe('1.2345678901234567')
        ->and(SystemSettingType::Float->deserialize('1.2345678901234567'))->toBe(1.2345678901234567)
        ->and(SystemSettingType::Boolean->validateAndSerialize(true))->toBe('true')
        ->and(SystemSettingType::Boolean->deserialize('true'))->toBeTrue()
        ->and(SystemSettingType::Json->validateAndSerialize(['a' => 1]))->toBe('{"a":1}')
        ->and(SystemSettingType::Json->deserialize('{"a":1}'))->toBe(['a' => 1])
        ->and(SystemSettingType::Json->validateAndSerialize('{}', allowCliStringCoercion: true))->toBe('{}')
        ->and(json_encode(SystemSettingType::Json->deserialize('{}')))->toBe('{}')
        ->and(SystemSettingType::Json->validateAndSerialize('[]', allowCliStringCoercion: true))->toBe('[]')
        ->and(SystemSettingType::Json->deserialize('[]'))->toBe([]);

    // P2-6: Reject integer overflow, null for non-string types, non-finite floats, and scalar JSON
    expect(static fn() => SystemSettingType::Integer->validateAndSerialize('9223372036854775808', allowCliStringCoercion: true))
        ->toThrow(SystemSettingsException::class, 'range');
    expect(static fn() => SystemSettingType::Integer->validateAndSerialize(null))
        ->toThrow(SystemSettingsException::class);
    expect(static fn() => SystemSettingType::Float->validateAndSerialize(null))
        ->toThrow(SystemSettingsException::class);
    expect(static fn() => SystemSettingType::Boolean->validateAndSerialize(null))
        ->toThrow(SystemSettingsException::class);
    expect(static fn() => SystemSettingType::Json->validateAndSerialize(null))
        ->toThrow(SystemSettingsException::class);
    expect(static fn() => SystemSettingType::Integer->validateAndSerialize(true))
        ->toThrow(SystemSettingsException::class);
    expect(static fn() => SystemSettingType::Float->validateAndSerialize(INF))
        ->toThrow(SystemSettingsException::class);
    expect(static fn() => SystemSettingType::Json->validateAndSerialize('raw-scalar'))
        ->toThrow(SystemSettingsException::class);
});

it('prevents stale-loader cache poisoning, encryption downgrades, rollback cache leaks, prefix collisions, blocklist bypasses, and partial CLI cache clears', function (): void {
    $cacheDir = sys_get_temp_dir() . '/larapix-hardening-cache-' . bin2hex(random_bytes(4));
    mkdir($cacheDir, 0750, true);

    try {
        $app = bootOptionalModulesApp(true, true, ':memory:', $cacheDir);
        $kernel = $app->container()->make(HttpKernel::class);
        $users = $app->container()->make(UserService::class);
        $rbac = $app->container()->make(RbacRepositoryInterface::class);
        $db = $app->container()->make(DatabaseManager::class);
        $cb = $app->container()->make(CodebookService::class);
        $ss = $app->container()->make(SystemSettingsService::class);
        $cbCache = $app->container()->make(CodebookCache::class);
        $ssCache = $app->container()->make(SystemSettingsCache::class);

        $admin = $users->create('Hardening Admin', 'h-admin@larapix.test', 'AdminSecret123!');
        $rbac->syncUserRoles($admin->id, ['admin']);
        $adminToken = (string) sysModSendJson($kernel, 'POST', '/api/v1/auth/login', [
            'email' => 'h-admin@larapix.test',
            'password' => 'AdminSecret123!',
        ])['body']['data']['access_token'];

        // 1. P1-1: Overlapping stale reader writes ONLY into superseded generation; next read sees fresh DB value!
        $cb->createSet('status', 'Status');
        $cb->createItem('status', 'open', 'Keep');

        $cbCache->rememberSetItems('status', true, static function () use ($cb): array {
            // Simulate writer updating DB & bumping generation WHILE reader is mid-flight
            $cb->updateItem('status', 'open', label: 'New Name');

            return [['id' => 1, 'set_id' => 1, 'set_code' => 'status', 'code' => 'open', 'label' => 'Keep', 'sort_order' => 0, 'is_active' => true]];
        });
        expect($cb->lookupItem('status', 'open')->label)->toBe('New Name');

        $ss->set('theme', 'mode', 'warm', isPublic: true);
        $ssCache->rememberItem('theme', 'mode', static function () use ($ss): array {
            $ss->set('theme', 'mode', 'cool', isPublic: true);

            return ['id' => 1, 'group' => 'theme', 'key' => 'mode', 'value' => 'warm', 'encrypted_value' => null, 'value_type' => 'string', 'is_public' => true, 'is_encrypted' => false, 'revision' => 1];
        });
        expect($ss->get('theme', 'mode'))->toBe('cool');

        // Public endpoint reads DB directly: revoking is_public hides setting immediately
        expect(sysModSendJson($kernel, 'GET', '/api/v1/settings/public')['body']['data'])->toHaveCount(1);
        expect(sysModSendJson($kernel, 'PUT', '/api/v1/settings/theme/mode', [
            'value' => 'cool',
            'value_type' => 'string',
            'is_public' => false,
        ], $adminToken)['status'])->toBe(200);
        expect(sysModSendJson($kernel, 'GET', '/api/v1/settings/public')['body']['data'])->toBe([]);

        // 2. P1-2: Updating an encrypted setting without `is_encrypted` preserves encryption; explicit downgrade requires confirmation
        expect(sysModSendJson($kernel, 'PUT', '/api/v1/settings/payments/provider_secret', [
            'value' => 'sk_live_v1',
            'value_type' => 'string',
            'is_encrypted' => true,
        ], $adminToken)['status'])->toBe(200);

        // HTTP update omitting `is_encrypted` MUST keep it encrypted!
        $omittedHttp = sysModSendJson($kernel, 'PUT', '/api/v1/settings/payments/provider_secret', [
            'value' => 'sk_live_v2',
            'value_type' => 'string',
        ], $adminToken);
        expect($omittedHttp['status'])->toBe(200)
            ->and($omittedHttp['body']['data']['is_encrypted'])->toBeTrue()
            ->and($omittedHttp['body']['data']['value'])->toBe(SystemSettingRecord::MASKED_VALUE);
        expect($db->connection()->table('system_settings')->where('key', 'provider_secret')->value('value'))->toBeNull()
            ->and($ss->get('payments', 'provider_secret'))->toBe('sk_live_v2');

        // CLI `settings:set` omitting `--encrypt` MUST keep it encrypted!
        $setCmd = new CommandTester(new SettingsSetCommand($app->container()));
        expect($setCmd->execute(['group' => 'payments', 'key' => 'provider_secret', 'value' => 'sk_live_v3']))->toBe(Command::SUCCESS);
        expect($db->connection()->table('system_settings')->where('key', 'provider_secret')->value('value'))->toBeNull()
            ->and($ss->get('payments', 'provider_secret'))->toBe('sk_live_v3');

        // HTTP explicit `is_encrypted: false` WITHOUT `allow_encryption_downgrade: true` MUST be rejected (422)
        expect(sysModSendJson($kernel, 'PUT', '/api/v1/settings/payments/provider_secret', [
            'value' => 'sk_live_plain',
            'value_type' => 'string',
            'is_encrypted' => false,
        ], $adminToken)['status'])->toBe(422);
        expect($ss->get('payments', 'provider_secret'))->toBe('sk_live_v3');

        // Explicit opt-in `allow_encryption_downgrade: true` allows intentional downgrade
        $downgraded = sysModSendJson($kernel, 'PUT', '/api/v1/settings/payments/provider_secret', [
            'value' => 'public_label_now',
            'value_type' => 'string',
            'is_encrypted' => false,
            'allow_encryption_downgrade' => true,
        ], $adminToken);
        expect($downgraded['status'])->toBe(200)
            ->and($downgraded['body']['data']['is_encrypted'])->toBeFalse()
            ->and($downgraded['body']['data']['value'])->toBe('public_label_now');

        // 3. P2-1: Outer transaction rollback MUST NOT leak uncommitted provisional values into shared cache
        $cb->updateItem('status', 'open', label: 'published');
        $ss->set('release', 'stage', 'published');
        expect($cb->lookupItem('status', 'open')->label)->toBe('published')
            ->and($ss->get('release', 'stage'))->toBe('published');

        try {
            $db->transaction(static function () use ($cb, $ss): void {
                $cb->updateItem('status', 'open', label: 'provisional');
                $ss->set('release', 'stage', 'provisional');
                expect($cb->lookupItem('status', 'open')->label)->toBe('provisional')
                    ->and($ss->get('release', 'stage'))->toBe('provisional');

                throw new RuntimeException('Rollback outer transaction');
            });
        } catch (RuntimeException) {
            // Expected rollback
        }

        expect($cb->lookupItem('status', 'open')->label)->toBe('published')
            ->and($ss->get('release', 'stage'))->toBe('published');

        // 4. P2-3: Per-installation CACHE_PREFIX isolates cache generations across apps sharing one store
        $sharedCacheManager = $app->container()->make(CacheManager::class);
        $cacheA = new SystemSettingsCache($sharedCacheManager, prefix: 'install_alpha');
        $cacheB = new SystemSettingsCache($sharedCacheManager, prefix: 'install_beta');
        $vABefore = $cacheA->currentVersion();
        $vBBefore = $cacheB->currentVersion();
        $cacheA->invalidateAll();
        expect($cacheA->currentVersion())->not->toBe($vABefore)
            ->and($cacheB->currentVersion())->toBe($vBBefore);

        // 5. P2-5: Blocklist canonicalizes camelCase, repeated separators, and config aliases
        foreach ([
            ['app', 'appKey'],
            ['security', 'jwtSecret'],
            ['db', 'db__password'],
            ['database', '---password---'],
            ['cache', 'redisPassword'],
            ['auth', 'turnstileSecret'],
            ['aws', 'awsSecretAccessKey'],
            ['crypto', 'encryptionKey'],
        ] as [$grp, $k]) {
            expect(static fn() => $ss->set($grp, $k, 'nope'))
                ->toThrow(SystemSettingsException::class, 'reserved for bootstrap/infrastructure secrets');
        }

        // 6. P2-7: settings:cache-clear rejects supplying only --group or only --key without invalidating everything
        $versionBefore = $ssCache->currentVersion();
        $clearCmd = new CommandTester(new SettingsCacheClearCommand($app->container()));
        expect($clearCmd->execute(['--group' => 'release']))->toBe(Command::INVALID)
            ->and($clearCmd->execute(['--key' => 'stage']))->toBe(Command::INVALID)
            ->and($ssCache->currentVersion())->toBe($versionBefore);
    } finally {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($cacheDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($cacheDir);
    }
})->skip(! extension_loaded('pdo_sqlite'), 'Requires ext-pdo_sqlite on the PHP runtime.');
