<?php

declare(strict_types=1);

namespace Larapi\Core\Services;

use Larapi\Core\Application\ServiceProvider;
use Larapi\Core\Contracts\ConfigInterface;
use Larapi\Core\Contracts\ContainerInterface;
use Larapi\Core\Contracts\EncrypterInterface;
use Larapi\Core\Contracts\PasswordHasherInterface;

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
