<?php

declare(strict_types=1);

namespace Larapix\Core\Application;

enum LifecycleStage: int
{
    case EnvironmentInitialization = 1;
    case ConfigurationLoading = 2;
    case ContainerInitialization = 3;
    case CoreServiceRegistration = 4;
    case FeatureConfigurationLoading = 5;
    case ModuleDiscovery = 6;
    case ExtensionDiscovery = 7;
    case DependencyValidation = 8;
    case ProviderRegistration = 9;
    case ModuleRegistration = 10;
    case ExtensionRegistration = 11;
    case RuntimeInitialization = 12;
    case ApplicationReady = 13;

    public function label(): string
    {
        return match ($this) {
            self::EnvironmentInitialization => 'Environment Initialization',
            self::ConfigurationLoading => 'Configuration Loading',
            self::ContainerInitialization => 'Container Initialization',
            self::CoreServiceRegistration => 'Core Service Registration',
            self::FeatureConfigurationLoading => 'Feature Configuration Loading',
            self::ModuleDiscovery => 'Module Discovery',
            self::ExtensionDiscovery => 'Extension Discovery',
            self::DependencyValidation => 'Dependency Validation',
            self::ProviderRegistration => 'Provider Registration',
            self::ModuleRegistration => 'Module Registration',
            self::ExtensionRegistration => 'Extension Registration',
            self::RuntimeInitialization => 'Runtime-Specific Initialization',
            self::ApplicationReady => 'Application Ready',
        };
    }
}
