<?php

declare(strict_types=1);

namespace Larapix\Core\Module;

use Larapix\Core\Contracts\ServiceProviderInterface;

final readonly class ModuleManifest
{
    /** @var list<string> */
    public const ALLOWED_AUDIT_EVENTS = [
        'created',
        'updated',
        'deleted',
        'restored',
    ];

    /**
     * @param  list<string>  $dependencies
     * @param  list<class-string<ServiceProviderInterface>>  $providers
     * @param  list<string>  $auditEvents
     * @param  list<string>  $auditExclude
     */
    public function __construct(
        public string $name,
        public string $version,
        public bool $enabled,
        public array $dependencies,
        public array $providers,
        public ?string $routes,
        public ?string $config,
        public string $basePath,
        public bool $allowAuditTrail = false,
        public array $auditEvents = [],
        public array $auditExclude = [],
        public ?string $migrations = null,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data, string $basePath, string $sourceLabel = 'manifest'): self
    {
        $name = $data['name'] ?? null;

        if (! is_string($name) || preg_match('/^[a-z][a-z0-9_-]*$/', $name) !== 1) {
            throw ModuleException::invalidManifest(
                $sourceLabel,
                'Field "name" must be a lowercase slug starting with a letter (a-z, 0-9, _, -).',
            );
        }

        $version = $data['version'] ?? '1.0.0';

        if (! is_string($version) || trim($version) === '') {
            throw ModuleException::invalidManifest($sourceLabel, 'Field "version" must be a non-empty string.');
        }

        $enabled = $data['enabled'] ?? true;

        if (! is_bool($enabled)) {
            throw ModuleException::invalidManifest($sourceLabel, 'Field "enabled" must be a boolean.');
        }

        $rawDependencies = $data['dependencies'] ?? [];

        if (! is_array($rawDependencies)) {
            throw ModuleException::invalidManifest($sourceLabel, 'Field "dependencies" must be a list of strings.');
        }

        $dependencies = [];

        foreach ($rawDependencies as $dependency) {
            if (! is_string($dependency) || trim($dependency) === '') {
                throw ModuleException::invalidManifest($sourceLabel, 'Each dependency must be a non-empty string.');
            }

            $dependencies[] = $dependency;
        }

        $rawProviders = $data['providers'] ?? [];

        if (! is_array($rawProviders)) {
            throw ModuleException::invalidManifest($sourceLabel, 'Field "providers" must be a list of ServiceProviderInterface class names.');
        }

        /** @var list<class-string<ServiceProviderInterface>> $providers */
        $providers = [];

        foreach ($rawProviders as $provider) {
            if (! is_string($provider) || ! class_exists($provider) || ! is_subclass_of($provider, ServiceProviderInterface::class)) {
                throw ModuleException::invalidManifest(
                    $sourceLabel,
                    sprintf('Provider "%s" must implement %s.', is_string($provider) ? $provider : get_debug_type($provider), ServiceProviderInterface::class),
                );
            }

            $providers[] = $provider;
        }

        $routes = $data['routes'] ?? null;

        if ($routes !== null && ! is_string($routes)) {
            throw ModuleException::invalidManifest($sourceLabel, 'Field "routes" must be a file path string or null.');
        }

        $config = $data['config'] ?? null;

        if ($config !== null && ! is_string($config)) {
            throw ModuleException::invalidManifest($sourceLabel, 'Field "config" must be a file path string or null.');
        }

        $migrations = $data['migrations'] ?? null;

        if ($migrations !== null && (! is_string($migrations) || trim($migrations) === '')) {
            throw ModuleException::invalidManifest($sourceLabel, 'Field "migrations" must be a directory path string or null.');
        }

        $allowAuditTrail = $data['allow_audit_trail'] ?? false;

        if (! is_bool($allowAuditTrail)) {
            throw ModuleException::invalidManifest($sourceLabel, 'Field "allow_audit_trail" must be a boolean.');
        }

        if ($name === 'audit_trails' && $allowAuditTrail) {
            throw ModuleException::invalidManifest(
                $sourceLabel,
                'The "audit_trails" module must never enable "allow_audit_trail".',
            );
        }

        $hasExplicitAuditEvents = array_key_exists('audit_events', $data);
        $rawAuditEvents = $hasExplicitAuditEvents
            ? $data['audit_events']
            : ($allowAuditTrail ? self::ALLOWED_AUDIT_EVENTS : []);

        if (! is_array($rawAuditEvents) || ! array_is_list($rawAuditEvents)) {
            throw ModuleException::invalidManifest($sourceLabel, 'Field "audit_events" must be a list of allowed event names.');
        }

        $auditEvents = [];

        foreach ($rawAuditEvents as $event) {
            if (! is_string($event) || trim($event) === '') {
                throw ModuleException::invalidManifest($sourceLabel, 'Each entry in "audit_events" must be a non-empty string.');
            }

            $normalizedEvent = strtolower(trim($event));

            if (! in_array($normalizedEvent, self::ALLOWED_AUDIT_EVENTS, true)) {
                throw ModuleException::invalidManifest(
                    $sourceLabel,
                    sprintf(
                        'Unsupported audit event "%s". Allowed events: %s.',
                        $event,
                        implode(', ', self::ALLOWED_AUDIT_EVENTS),
                    ),
                );
            }

            $auditEvents[] = $normalizedEvent;
        }

        if (! $hasExplicitAuditEvents && ! $allowAuditTrail) {
            $auditEvents = [];
        }

        $hasExplicitAuditExclude = array_key_exists('audit_exclude', $data);
        $rawAuditExclude = $hasExplicitAuditExclude ? $data['audit_exclude'] : [];

        if (! is_array($rawAuditExclude) || ! array_is_list($rawAuditExclude)) {
            throw ModuleException::invalidManifest($sourceLabel, 'Field "audit_exclude" must be a list of attribute names.');
        }

        $auditExclude = [];

        foreach ($rawAuditExclude as $attribute) {
            if (! is_string($attribute) || trim($attribute) === '') {
                throw ModuleException::invalidManifest($sourceLabel, 'Each entry in "audit_exclude" must be a non-empty string.');
            }

            $auditExclude[] = strtolower(trim($attribute));
        }

        return new self(
            name: $name,
            version: $version,
            enabled: $enabled,
            dependencies: array_values(array_unique($dependencies)),
            providers: $providers,
            routes: $routes,
            config: $config,
            basePath: rtrim($basePath, '/'),
            allowAuditTrail: $allowAuditTrail,
            auditEvents: array_values(array_unique($auditEvents)),
            auditExclude: array_values(array_unique($auditExclude)),
            migrations: $migrations !== null ? rtrim(trim($migrations), '/') : null,
        );
    }

    public function allowsAuditEvent(string $event): bool
    {
        return $this->enabled
            && $this->allowAuditTrail
            && $this->name !== 'audit_trails'
            && in_array(strtolower(trim($event)), $this->auditEvents, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'version' => $this->version,
            'enabled' => $this->enabled,
            'dependencies' => $this->dependencies,
            'providers' => $this->providers,
            'routes' => $this->routes,
            'config' => $this->config,
            'base_path' => $this->basePath,
            'allow_audit_trail' => $this->allowAuditTrail,
            'audit_events' => $this->auditEvents,
            'audit_exclude' => $this->auditExclude,
            'migrations' => $this->migrations,
        ];
    }
}
