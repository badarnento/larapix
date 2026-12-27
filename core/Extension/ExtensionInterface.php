<?php

declare(strict_types=1);

namespace Larapix\Core\Extension;

use Larapix\Core\Application\RuntimeMode;

interface ExtensionInterface
{
    public function name(): string;

    /**
     * Other extension names that must be enabled before this extension boots.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public function dependencies(array $config = []): array;

    /**
     * Map of required class/interface names (or "ext:<php_extension>") to
     * Composer package suggestions, validated fail-fast only when enabled.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, string>
     */
    public function requiredSymbols(array $config = []): array;

    /**
     * Runtime modes in which this extension should register and boot.
     *
     * @return list<RuntimeMode>
     */
    public function supportedRuntimes(): array;

    /**
     * Primary container service contracts provided by this extension.
     * When disabled, resolving any of these throws ExtensionNotEnabledException.
     *
     * @return list<string>
     */
    public function providedServices(): array;

    public function register(ExtensionContext $context): void;

    public function boot(ExtensionContext $context): void;
}
