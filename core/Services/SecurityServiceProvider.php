<?php

declare(strict_types=1);

namespace Larapix\Core\Services;

use Larapix\Core\Application\ServiceProvider;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Contracts\EncrypterInterface;
use Larapix\Core\Contracts\PasswordHasherInterface;

final class SecurityServiceProvider extends ServiceProvider
{
    public function register(ContainerInterface $container): void
    {
        $container->singleton(PasswordHasherInterface::class, static function () use ($container): PasswordHasherInterface {
            $config = $container->make(ConfigInterface::class);
            $rounds = $config->int('auth.bcrypt_rounds', 12);

            return new BcryptPasswordHasher($rounds);
        });

        $container->singleton(EncrypterInterface::class, static function () use ($container): EncrypterInterface {
            $rawKey = $container->make(ConfigInterface::class)->get('app.key');

            return new AesEncrypterAdapter(is_string($rawKey) ? $rawKey : null);
        });
    }
}
