<?php

declare(strict_types=1);

namespace Larapix\Core\Application;

use Closure;
use Illuminate\Contracts\Events\Dispatcher as IlluminateEventDispatcherContract;
use Illuminate\Events\Dispatcher as IlluminateEventDispatcher;
use Larapix\Core\Contracts\ApplicationInterface;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Contracts\RateLimiterStoreInterface;
use Larapix\Core\Contracts\ServiceProviderInterface;
use Larapix\Core\Extension\ExtensionInterface;
use Larapix\Core\Extension\ExtensionManager;
use Larapix\Core\Http\ExceptionRenderer;
use Larapix\Core\Http\HttpKernel;
use Larapix\Core\Http\Middleware\ApiKeyMiddleware;
use Larapix\Core\Http\Middleware\CorsMiddleware;
use Larapix\Core\Http\Middleware\InMemoryRateLimiterStore;
use Larapix\Core\Http\Middleware\RateLimitMiddleware;
use Larapix\Core\Http\Middleware\SecurityHeadersMiddleware;
use Larapix\Core\Http\Middleware\TrustedProxiesMiddleware;
use Larapix\Core\Http\RequestContext;
use Larapix\Core\Http\ResettableRegistry;
use Larapix\Core\Http\ResponseEmitter;
use Larapix\Core\Http\Router;
use Larapix\Core\Http\ValidatorFactory;
use Larapix\Core\Module\ModuleManager;
use Larapix\Core\Module\ModuleManifest;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Independent Larapix Application composition root.
 *
 * Coordinates specialized managers without inheriting from Laravel's
 * Illuminate\Foundation\Application or relying on global static facades.
 */
final class Application implements ApplicationInterface
{
    private readonly string $basePath;

    private readonly ContainerAdapter $container;

    private ConfigRepository $config;

    private readonly ResettableRegistry $resettables;

    private readonly ModuleManager $modules;

    private readonly ExtensionManager $extensions;

    private readonly EnvLoader $envLoader;

    private readonly ConfigLoader $configLoader;

    private readonly RuntimeConfigValidator $runtimeValidator;

    private RuntimeMode $runtimeMode = RuntimeMode::Http;

    private bool $booted = false;

    /** @var list<LifecycleStage> */
    private array $completedStages = [];

    /** @var list<class-string<ServiceProviderInterface>|ServiceProviderInterface> */
    private array $providerDefinitions = [];

    /** @var list<ServiceProviderInterface> */
    private array $providers = [];

    /** @var array<string, bool> */
    private array $enabledFeatures = [];

    /** @var list<string> */
    private array $routeFiles = [];

    /** @var list<string|ModuleManifest> */
    private array $moduleEntries = [];

    /** @var list<class-string<ExtensionInterface>|ExtensionInterface> */
    private array $extensionDefinitions = [];

    /** @var array<string, array<string, mixed>> */
    private array $featureOverrides = [];

    /** @var list<string> */
    private array $capabilities = ['core', 'http', 'database', 'cache', 'logging'];

    private bool $loadEnvFile = true;

    public function __construct(
        string $basePath,
        ?ContainerAdapter $container = null,
        ?EnvLoader $envLoader = null,
        ?ConfigLoader $configLoader = null,
        ?RuntimeConfigValidator $runtimeValidator = null,
    ) {
        $this->basePath = rtrim($basePath, '/');
        $this->container = $container ?? new ContainerAdapter();
        $this->config = new ConfigRepository();
        $this->resettables = new ResettableRegistry();
        $this->modules = new ModuleManager();
        $this->extensions = new ExtensionManager();
        $this->envLoader = $envLoader ?? new EnvLoader();
        $this->configLoader = $configLoader ?? new ConfigLoader();
        $this->runtimeValidator = $runtimeValidator ?? new RuntimeConfigValidator();
    }

    /**
     * @param  list<class-string<ServiceProviderInterface>|ServiceProviderInterface>  $providers
     */
    public function withProviders(array $providers): self
    {
        foreach ($providers as $provider) {
            $this->providerDefinitions[] = $provider;
        }

        return $this;
    }

    public function withoutEnvLoading(): self
    {
        $this->loadEnvFile = false;

        return $this;
    }

    public function withRouteFile(string $path): self
    {
        $this->routeFiles[] = $path;

        return $this;
    }

    /**
     * @param  list<string|ModuleManifest>  $modules
     */
    public function withModules(array $modules): self
    {
        foreach ($modules as $module) {
            $this->moduleEntries[] = $module;
        }

        return $this;
    }

    /**
     * @param  list<string>  $capabilities
     */
    public function withCapabilities(array $capabilities): self
    {
        foreach ($capabilities as $capability) {
            $this->capabilities[] = $capability;
        }

        return $this;
    }

    /**
     * @param  list<class-string<ExtensionInterface>|ExtensionInterface>  $extensions
     */
    public function withExtensions(array $extensions): self
    {
        foreach ($extensions as $extension) {
            $this->extensionDefinitions[] = $extension;
        }

        return $this;
    }

    /**
     * @param  array<string, array<string, mixed>>  $overrides
     */
    public function withFeatureOverrides(array $overrides): self
    {
        foreach ($overrides as $name => $settings) {
            $this->featureOverrides[$name] = $settings;
        }

        return $this;
    }

    public function boot(RuntimeMode $mode = RuntimeMode::Http): void
    {
        if ($this->booted) {
            throw LifecycleException::alreadyBooted();
        }

        $this->runtimeMode = $mode;
        $this->completedStages = [];

        $this->runStage(LifecycleStage::EnvironmentInitialization, $this->initializeEnvironment(...));
        $this->runStage(LifecycleStage::ConfigurationLoading, $this->loadConfiguration(...));
        $this->runStage(LifecycleStage::ContainerInitialization, $this->initializeContainer(...));
        $this->runStage(LifecycleStage::CoreServiceRegistration, $this->registerCoreServices(...));
        $this->runStage(LifecycleStage::FeatureConfigurationLoading, $this->loadFeatureConfiguration(...));
        $this->runStage(LifecycleStage::ModuleDiscovery, $this->discoverModules(...));
        $this->runStage(LifecycleStage::ExtensionDiscovery, $this->discoverExtensions(...));
        $this->runStage(LifecycleStage::DependencyValidation, function () use ($mode): void {
            $this->validateDependencies($mode);
        });
        $this->runStage(LifecycleStage::ProviderRegistration, $this->registerProviders(...));
        $this->runStage(LifecycleStage::ModuleRegistration, $this->registerModules(...));
        $this->runStage(LifecycleStage::ExtensionRegistration, function () use ($mode): void {
            $this->registerExtensions($mode);
        });
        $this->runStage(LifecycleStage::RuntimeInitialization, function () use ($mode): void {
            $this->initializeRuntime($mode);
        });
        $this->runStage(LifecycleStage::ApplicationReady, function () use ($mode): void {
            $this->bootApplication($mode);
        });

        $this->booted = true;
    }

    public function basePath(string $path = ''): string
    {
        return $this->joinPath($this->basePath, $path);
    }

    public function configPath(string $path = ''): string
    {
        return $this->joinPath($this->basePath . '/config', $path);
    }

    public function storagePath(string $path = ''): string
    {
        return $this->joinPath($this->basePath . '/storage', $path);
    }

    /**
     * Returns the release-private framework cache directory (config.php, modules.php, routes.php).
     * Honors LARAPIX_CACHE_PATH so container deployments can keep release caches isolated from shared storage.
     */
    public function cachePath(string $path = ''): string
    {
        $configured = Env::nullableString('LARAPIX_CACHE_PATH');

        if ($configured !== null && trim($configured) !== '') {
            $trimmed = trim($configured);
            $base = str_starts_with($trimmed, '/')
                ? rtrim($trimmed, '/')
                : $this->basePath($trimmed);

            return $this->joinPath($base, $path);
        }

        return $this->joinPath($this->storagePath('framework/cache'), $path);
    }

    public function moduleCachePath(?ConfigInterface $config = null): string
    {
        $source = $config ?? $this->config;
        $configured = $source->get('modules.cache_path');

        if (is_string($configured) && trim($configured) !== '') {
            $trimmed = trim($configured);

            return str_starts_with($trimmed, '/') ? $trimmed : $this->basePath($trimmed);
        }

        return $this->cachePath('modules.php');
    }

    /**
     * Single canonical route loader shared by HTTP runtime boot, `route:list`, and `optimize`.
     */
    public function loadRoutes(Router $router, bool $useCache = true, ?ModuleManager $modules = null): void
    {
        if ($useCache && $this->routeFiles === [] && $modules === null) {
            if ($router->loadCompiledRoutes($this->cachePath('routes.php'))) {
                return;
            }
        }

        ($modules ?? $this->modules)->registerRoutes($router);

        $defaultApiRoutes = $this->basePath('routes/api.php');

        if (is_file($defaultApiRoutes)) {
            $router->loadRoutesFile($defaultApiRoutes);
        }

        foreach ($this->routeFiles as $routeFile) {
            $router->loadRoutesFile($routeFile);
        }
    }

    /**
     * Discovers and validates modules directly from disk (bypassing any stale compiled cache)
     * against a freshly loaded ConfigRepository. Used by `php artisan optimize`.
     */
    public function discoverFreshModules(ConfigRepository $freshConfig): ModuleManager
    {
        $freshManager = new ModuleManager();
        $freshManager->discover(
            explicitEntries: $this->moduleEntries,
            cacheFile: null,
            scanDirectories: $this->resolveModuleScanDirectories($freshConfig),
            composerInstalledJson: $this->resolveComposerInstalledJson($freshConfig),
        );

        $this->resolveEnabledFeatures($freshConfig);
        $extensions = new ExtensionManager();
        $extensions->discover($this->extensionDefinitions, $this->container);
        // The optimizer publishes routes for the HTTP kernel.
        $this->validateModuleCapabilities($freshManager, $extensions, $freshConfig, RuntimeMode::Http);

        return $freshManager;
    }

    public function environment(): string
    {
        return $this->config->string('app.env', 'production');
    }

    public function isDebug(): bool
    {
        return $this->config->bool('app.debug', false);
    }

    public function isBooted(): bool
    {
        return $this->booted;
    }

    /**
     * @return list<LifecycleStage>
     */
    public function completedStages(): array
    {
        return $this->completedStages;
    }

    public function runtimeMode(): RuntimeMode
    {
        return $this->runtimeMode;
    }

    public function container(): ContainerInterface
    {
        return $this->container;
    }

    public function containerAdapter(): ContainerAdapter
    {
        return $this->container;
    }

    public function config(): ConfigInterface
    {
        return $this->config;
    }

    public function resettables(): ResettableRegistry
    {
        return $this->resettables;
    }

    public function modules(): ModuleManager
    {
        return $this->modules;
    }

    public function extensions(): ExtensionManager
    {
        return $this->extensions;
    }

    public function isFeatureEnabled(string $feature): bool
    {
        return $this->enabledFeatures[$feature] ?? false;
    }

    /**
     * @return array<string, bool>
     */
    public function features(): array
    {
        return $this->enabledFeatures;
    }

    /**
     * @param  Closure(): void  $step
     */
    private function runStage(LifecycleStage $stage, Closure $step): void
    {
        try {
            $step();
            $this->completedStages[] = $stage;
        } catch (LifecycleException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw LifecycleException::stageFailed($stage, $exception);
        }
    }

    private function initializeEnvironment(): void
    {
        if ($this->loadEnvFile) {
            $this->envLoader->load($this->basePath);
        }
    }

    private function loadConfiguration(): void
    {
        $this->config = $this->configLoader->load($this->configPath(), $this->cachePath('config.php'));

        date_default_timezone_set($this->config->string('app.timezone', 'UTC'));
        $this->runtimeValidator->validate($this->config);
    }

    private function initializeContainer(): void
    {
        $this->container->instance(self::class, $this);
        $this->container->instance(ApplicationInterface::class, $this);
        $this->container->instance(ContainerAdapter::class, $this->container);
        $this->container->instance(ContainerInterface::class, $this->container);
        $this->container->instance(ConfigRepository::class, $this->config);
        $this->container->instance(ConfigInterface::class, $this->config);
        $this->container->instance(ResettableRegistry::class, $this->resettables);
        $this->container->instance(ModuleManager::class, $this->modules);
        $this->container->instance(ExtensionManager::class, $this->extensions);
    }

    private function registerCoreServices(): void
    {
        $requestContext = new RequestContext();
        $this->container->instance(RequestContext::class, $requestContext);
        $this->resettables->register($requestContext);

        $this->container->singleton(EventDispatcher::class, function (): EventDispatcher {
            return new EventDispatcher($this->container->underlying());
        });

        $this->container->singleton(IlluminateEventDispatcher::class, function (): IlluminateEventDispatcher {
            return $this->container->make(EventDispatcher::class);
        });

        $this->container->singleton(IlluminateEventDispatcherContract::class, function (): IlluminateEventDispatcherContract {
            return $this->container->make(EventDispatcher::class);
        });

        $this->container->singleton(ValidatorFactory::class, static fn(): ValidatorFactory => new ValidatorFactory());

        $this->container->singleton(
            RateLimiterStoreInterface::class,
            static fn(): RateLimiterStoreInterface => new InMemoryRateLimiterStore(),
        );

        $this->container->singleton(Router::class, function (): Router {
            $router = new Router(
                $this->container->make(IlluminateEventDispatcherContract::class),
                $this->container,
            );

            $router->aliasMiddleware('api.key', ApiKeyMiddleware::class);
            $router->aliasMiddleware('throttle', RateLimitMiddleware::class);

            return $router;
        });

        $this->container->singleton(ResponseEmitter::class, static fn(): ResponseEmitter => new ResponseEmitter());

        $this->container->singleton(LoggerInterface::class, static fn(): LoggerInterface => new NullLogger());

        $this->container->singleton(ExceptionRenderer::class, function (): ExceptionRenderer {
            return new ExceptionRenderer(
                $this->container->make(RequestContext::class),
                $this->container->make(LoggerInterface::class),
                $this->isDebug(),
            );
        });

        $this->container->singleton(HttpKernel::class, function (): HttpKernel {
            return new HttpKernel(
                container: $this->container,
                router: $this->container->make(Router::class),
                exceptions: $this->container->make(ExceptionRenderer::class),
                context: $this->container->make(RequestContext::class),
                resettables: $this->resettables,
                globalMiddleware: [
                    SecurityHeadersMiddleware::class,
                    CorsMiddleware::class,
                ],
            );
        });
    }

    private function loadFeatureConfiguration(): void
    {
        $this->enabledFeatures = $this->resolveEnabledFeatures($this->config);
    }

    private function discoverModules(): void
    {
        $this->modules->discover(
            explicitEntries: $this->moduleEntries,
            cacheFile: $this->moduleCachePath($this->config),
            scanDirectories: $this->resolveModuleScanDirectories($this->config),
            composerInstalledJson: $this->resolveComposerInstalledJson($this->config),
        );
    }

    private function discoverExtensions(): void
    {
        $this->extensions->discover($this->extensionDefinitions, $this->container);
    }

    private function validateDependencies(RuntimeMode $mode): void
    {
        $this->validateModuleCapabilities($this->modules, $this->extensions, $this->config, $mode);
    }

    private function validateModuleCapabilities(ModuleManager $modules, ExtensionManager $extensions, ConfigRepository $config, RuntimeMode $mode): void
    {
        $features = array_filter($config->array('features', []), 'is_string', ARRAY_FILTER_USE_KEY);
        $extensions->validate($features, $mode);
        $active = array_map(static fn(ExtensionInterface $extension): string => $extension->name(), $extensions->active());
        $modules->validate([...$this->capabilities, ...$active]);
    }

    private function registerProviders(): void
    {
        $this->providers = [];

        foreach ($this->providerDefinitions as $definition) {
            $provider = is_string($definition)
                ? $this->container->make($definition)
                : $definition;

            $provider->register($this->container);
            $this->providers[] = $provider;
        }
    }

    private function registerModules(): void
    {
        $this->modules->register($this);
    }

    private function registerExtensions(RuntimeMode $mode): void
    {
        $this->extensions->register($this, $mode);
    }

    private function initializeRuntime(RuntimeMode $mode): void
    {
        if ($mode !== RuntimeMode::Http) {
            return;
        }

        TrustedProxiesMiddleware::configureFromConfig($this->config);
        $this->loadRoutes($this->container->make(Router::class), useCache: true);
    }

    private function bootApplication(RuntimeMode $mode): void
    {
        foreach ($this->providers as $provider) {
            $provider->boot($this);
        }

        $this->modules->boot($this);
        $this->extensions->boot($this, $mode);
    }

    /**
     * @return array<string, bool>
     */
    private function resolveEnabledFeatures(ConfigRepository $config): array
    {
        foreach ($this->featureOverrides as $featureName => $overrideSettings) {
            $existing = $config->get('features.' . $featureName, []);
            $merged = is_array($existing) ? array_merge($existing, $overrideSettings) : $overrideSettings;
            $config->set('features.' . $featureName, $merged);
        }

        $features = $config->array('features', []);
        $resolved = [];

        foreach ($features as $name => $settings) {
            if (! is_string($name)) {
                continue;
            }

            $resolved[$name] = is_array($settings) && ($settings['enabled'] ?? false) === true;
        }

        return $resolved;
    }

    /**
     * @return list<string>
     */
    private function resolveModuleScanDirectories(ConfigInterface $config): array
    {
        $scanDirectories = [];

        if (! $config->bool('modules.auto_discover', false)) {
            return $scanDirectories;
        }

        foreach ($config->array('modules.paths', ['app/Modules']) as $path) {
            if (! is_string($path) || $path === '') {
                continue;
            }

            $scanDirectories[] = str_starts_with($path, '/') ? $path : $this->basePath($path);
        }

        return $scanDirectories;
    }

    private function resolveComposerInstalledJson(ConfigInterface $config): ?string
    {
        return $config->bool('modules.discover_composer_packages', false)
            ? $this->basePath('vendor/composer/installed.json')
            : null;
    }

    private function joinPath(string $base, string $path): string
    {
        if ($path === '') {
            return $base;
        }

        return $base . '/' . ltrim($path, '/');
    }
}
