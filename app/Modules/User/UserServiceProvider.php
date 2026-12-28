<?php

declare(strict_types=1);

namespace App\Modules\User;

use App\Modules\Auth\RbacRepositoryInterface;
use App\Modules\Auth\UserCredentialsProviderInterface;
use App\Modules\Auth\UserSessionInvalidatorInterface;
use Larapix\Core\Application\ServiceProvider;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Contracts\PasswordHasherInterface;
use Larapix\Core\Contracts\TransactionManagerInterface;
use Larapix\Core\Database\DatabaseManager;

final class UserServiceProvider extends ServiceProvider
{
    public function register(ContainerInterface $container): void
    {
        $container->singleton(EloquentUserRepository::class, static function () use ($container): EloquentUserRepository {
            return new EloquentUserRepository(
                $container->make(DatabaseManager::class),
            );
        });

        $container->singleton(UserRepositoryInterface::class, static function () use ($container): UserRepositoryInterface {
            return $container->make(EloquentUserRepository::class);
        });

        $container->singleton(
            UserCredentialsProviderInterface::class,
            static function () use ($container): UserCredentialsProviderInterface {
                return $container->make(EloquentUserRepository::class);
            },
        );

        $container->bind(UserService::class, static function () use ($container): UserService {
            $config = $container->make(ConfigInterface::class);

            return new UserService(
                users: $container->make(UserRepositoryInterface::class),
                hasher: $container->make(PasswordHasherInterface::class),
                rbac: $container->has(RbacRepositoryInterface::class)
                    ? $container->make(RbacRepositoryInterface::class)
                    : null,
                defaultRole: $config->string('auth.rbac.default_role', 'user'),
                sessionInvalidator: $container->has(UserSessionInvalidatorInterface::class)
                    ? $container->make(UserSessionInvalidatorInterface::class)
                    : null,
                transactions: $container->has(TransactionManagerInterface::class)
                    ? $container->make(TransactionManagerInterface::class)
                    : null,
            );
        });
    }
}
