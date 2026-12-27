<?php

declare(strict_types=1);

use Larapi\Core\Application\ConfigRepository;
use Larapi\Core\Application\ConfigurationException;
use Larapi\Core\Contracts\AuthenticatableInterface;
use Larapi\Core\Http\RequestContext;
use Larapi\Core\Services\LoggerFactory;
use Larapi\Core\Services\RequestContextProcessor;
use Larapi\Core\Services\SensitiveDataRedactor;
use Monolog\Handler\TestHandler;
use Monolog\Logger;

it('attaches request_id and user_id dynamically and recursively redacts sensitive keys without dropping context', function (): void {
    $context = new RequestContext('01944c44-0000-7000-8000-000000000099');
    $context->setUser(new class implements AuthenticatableInterface {
        public function getAuthIdentifier(): int|string
        {
            return 'user-7';
        }

        public function getAuthClaims(): array
        {
            return [];
        }
    });

    $testHandler = new TestHandler();
    $logger = new Logger(
        'larapi-test',
        [$testHandler],
        [
            new RequestContextProcessor($context),
            new SensitiveDataRedactor(['password', 'refresh_token', 'x-api-key']),
        ],
    );

    $logger->info('Auth attempt', [
        'email' => 'dev@example.com',
        'password' => 'super-secret',
        'nested' => [
            'refresh_token' => 'tok_123',
            'safe_flag' => true,
        ],
        'headers' => [
            'X-API-Key' => 'key_abc',
        ],
    ]);

    $records = $testHandler->getRecords();

    expect($records)->toHaveCount(1)
        ->and($records[0]->extra['request_id'])->toBe('01944c44-0000-7000-8000-000000000099')
        ->and($records[0]->extra['user_id'])->toBe('user-7')
        ->and($records[0]->context['email'])->toBe('dev@example.com')
        ->and($records[0]->context['password'])->toBe('[REDACTED]')
        ->and($records[0]->context['nested']['refresh_token'])->toBe('[REDACTED]')
        ->and($records[0]->context['nested']['safe_flag'])->toBeTrue()
        ->and($records[0]->context['headers']['X-API-Key'])->toBe('[REDACTED]');

    // After worker reset, next log record must NOT leak previous user_id
    $context->reset();
    $logger->info('Next request');
    $records = $testHandler->getRecords();

    expect($records)->toHaveCount(2)
        ->and($records[1]->extra['request_id'])->not->toBe('01944c44-0000-7000-8000-000000000099')
        ->and(array_key_exists('user_id', $records[1]->extra))->toBeFalse();
});

it('detects circular stack definitions in LoggerFactory', function (): void {
    $config = new ConfigRepository([
        'app' => ['name' => 'Larapi'],
        'logging' => [
            'default' => 'a',
            'channels' => [
                'a' => ['driver' => 'stack', 'channels' => ['b']],
                'b' => ['driver' => 'stack', 'channels' => ['a']],
            ],
        ],
    ]);

    $factory = new LoggerFactory($config, new RequestContext(), sys_get_temp_dir());

    expect(static fn() => $factory->create())
        ->toThrow(ConfigurationException::class, 'Circular logging stack');
});
