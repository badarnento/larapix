<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Modules\Auth\Http\AuthenticateMiddleware;
use App\Modules\Auth\Http\RequirePermissionMiddleware;
use App\Modules\Auth\Http\RequireRoleMiddleware;
use App\Modules\Auth\Otp\CloudflareTurnstileVerifier;
use App\Modules\Auth\Otp\DatabaseOtpRepository;
use App\Modules\Auth\Otp\LogOtpDelivery;
use App\Modules\Auth\Otp\OtpDeliveryInterface;
use App\Modules\Auth\Otp\OtpRepositoryInterface;
use App\Modules\Auth\Otp\OtpService;
use App\Modules\Auth\Otp\TurnstileVerifierInterface;
use App\Modules\Auth\Rbac\DatabaseRbacRepository;
use App\Modules\Auth\Rbac\RbacService;
use App\Modules\Auth\RefreshTokens\DatabaseRefreshTokenRepository;
use App\Modules\Auth\RefreshTokens\RefreshCookieFactory;
use App\Modules\Auth\RefreshTokens\RefreshTokenRepositoryInterface;
use App\Modules\Auth\RefreshTokens\RefreshTokenService;
use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Application\ServiceProvider;
use Larapix\Core\Contracts\ApplicationInterface;
use Larapix\Core\Contracts\AuthGuardInterface;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Contracts\PasswordHasherInterface;
use Larapix\Core\Database\DatabaseManager;
use Larapix\Core\Http\RequestContext;
use Larapix\Core\Http\ResettableRegistry;
use Larapix\Core\Http\Router;
use Psr\Log\LoggerInterface;

final class AuthServiceProvider extends ServiceProvider
{
    public function register(ContainerInterface $container): void
    {
        $container->singleton(TokenIssuerInterface::class, static function () use ($container): TokenIssuerInterface {
            $config = $container->make(ConfigInterface::class);
            $rawSecret = $config->get('auth.jwt.secret');
            $rawAudience = $config->get('auth.jwt.audience');

            return new FirebaseJwtTokenService(
                secret: is_string($rawSecret) ? $rawSecret : null,
                algorithm: $config->string('auth.jwt.algorithm', 'HS256'),
                ttlSeconds: $config->int('auth.jwt.ttl', 900),
                issuer: $config->string('auth.jwt.issuer', 'larapix'),
                leeway: $config->int('auth.jwt.leeway', 0),
                audience: is_string($rawAudience) && trim($rawAudience) !== '' ? trim($rawAudience) : null,
            );
        });

        $container->singleton(RefreshCookieFactory::class, static function () use ($container): RefreshCookieFactory {
            $config = $container->make(ConfigInterface::class);
            $rawDomain = $config->get('auth.refresh_token.cookie.domain');

            return new RefreshCookieFactory(
                transport: $config->string('auth.refresh_token.transport', RefreshCookieFactory::TRANSPORT_COOKIE),
                name: $config->string('auth.refresh_token.cookie.name', 'larapix_rt'),
                path: $config->string('auth.refresh_token.cookie.path', '/api/v1/auth'),
                domain: is_string($rawDomain) && trim($rawDomain) !== '' ? trim($rawDomain) : null,
                secure: $config->bool('auth.refresh_token.cookie.secure', false),
                sameSite: $config->string('auth.refresh_token.cookie.same_site', 'Lax'),
            );
        });

        $container->singleton(
            RefreshTokenRepositoryInterface::class,
            static fn(): RefreshTokenRepositoryInterface => new DatabaseRefreshTokenRepository(
                $container->make(DatabaseManager::class),
            ),
        );

        $container->singleton(
            RbacRepositoryInterface::class,
            static fn(): RbacRepositoryInterface => new DatabaseRbacRepository(
                $container->make(DatabaseManager::class),
            ),
        );

        $container->singleton(
            OtpRepositoryInterface::class,
            static fn(): OtpRepositoryInterface => new DatabaseOtpRepository(
                $container->make(DatabaseManager::class),
            ),
        );

        $container->singleton(OtpDeliveryInterface::class, static function () use ($container): OtpDeliveryInterface {
            $config = $container->make(ConfigInterface::class);

            return new LogOtpDelivery(
                logger: $container->make(LoggerInterface::class),
                environment: $config->string('app.env', 'production'),
            );
        });

        $container->singleton(TurnstileVerifierInterface::class, static function () use ($container): TurnstileVerifierInterface {
            $config = $container->make(ConfigInterface::class);
            $rawSecret = $config->get('auth.turnstile.secret');

            return new CloudflareTurnstileVerifier(
                secret: is_string($rawSecret) ? $rawSecret : null,
                logger: $container->make(LoggerInterface::class),
                verifyUrl: $config->string('auth.turnstile.verify_url', 'https://challenges.cloudflare.com/turnstile/v0/siteverify'),
                timeoutSeconds: $config->int('auth.turnstile.timeout_seconds', 5),
            );
        });

        $container->singleton(OtpService::class, static function () use ($container): OtpService {
            $config = $container->make(ConfigInterface::class);

            return new OtpService(
                otps: $container->make(OtpRepositoryInterface::class),
                delivery: $container->make(OtpDeliveryInterface::class),
                hasher: $container->make(PasswordHasherInterface::class),
                logger: $container->make(LoggerInterface::class),
                enabled: $config->bool('auth.otp.enabled', false),
                ttlSeconds: $config->int('auth.otp.ttl_seconds', 300),
                resendCooldownSeconds: $config->int('auth.otp.resend_cooldown_seconds', 60),
                maxAttempts: $config->int('auth.otp.max_attempts', 5),
            );
        });

        $container->singleton(RefreshTokenService::class, static function () use ($container): RefreshTokenService {
            $config = $container->make(ConfigInterface::class);

            return new RefreshTokenService(
                refreshTokens: $container->make(RefreshTokenRepositoryInterface::class),
                credentialsProvider: $container->make(UserCredentialsProviderInterface::class),
                rbac: $container->make(RbacRepositoryInterface::class),
                tokens: $container->make(TokenIssuerInterface::class),
                logger: $container->make(LoggerInterface::class),
                ttlSeconds: $config->int('auth.refresh_token.ttl', 1209600),
                maxSessions: $config->int('auth.refresh_token.max_sessions', 2),
                reuseGraceSeconds: $config->int('auth.refresh_token.reuse_grace_seconds', 30),
            );
        });

        $container->singleton(LoginService::class, static function () use ($container): LoginService {
            $config = $container->make(ConfigInterface::class);

            return new LoginService(
                credentialsProvider: $container->make(UserCredentialsProviderInterface::class),
                rbac: $container->make(RbacRepositoryInterface::class),
                hasher: $container->make(PasswordHasherInterface::class),
                refreshTokens: $container->make(RefreshTokenService::class),
                otp: $container->make(OtpService::class),
                turnstile: $container->make(TurnstileVerifierInterface::class),
                turnstileEnabled: $config->bool('auth.turnstile.enabled', false),
            );
        });

        $container->singleton(RbacService::class, static function () use ($container): RbacService {
            $config = $container->make(ConfigInterface::class);

            return new RbacService(
                rbac: $container->make(RbacRepositoryInterface::class),
                credentialsProvider: $container->make(UserCredentialsProviderInterface::class),
                freshLookup: $config->bool('auth.rbac.fresh_lookup', false),
            );
        });

        $container->singleton(AuthGuardInterface::class, static function () use ($container): AuthGuardInterface {
            $config = $container->make(ConfigInterface::class);

            $guard = new JwtAuthGuard(
                tokens: $container->make(TokenIssuerInterface::class),
                context: $container->make(RequestContext::class),
                sessions: $container->make(RefreshTokenRepositoryInterface::class),
                statefulAccessToken: $config->bool('auth.jwt.stateful_access_token', true),
            );

            $container->make(ResettableRegistry::class)->register($guard);

            return $guard;
        });
    }

    public function boot(ApplicationInterface $app): void
    {
        if (! $app->container()->bound(UserCredentialsProviderInterface::class)) {
            throw new ConfigurationException(
                'Auth module requires a UserCredentialsProviderInterface binding. Enable the User module or bind a custom provider.',
            );
        }

        if ($app->runtimeMode() !== RuntimeMode::Http) {
            return;
        }

        $router = $app->container()->make(Router::class);
        $router->aliasMiddleware('auth', AuthenticateMiddleware::class);
        $router->aliasMiddleware('role', RequireRoleMiddleware::class);
        $router->aliasMiddleware('permission', RequirePermissionMiddleware::class);
    }
}
