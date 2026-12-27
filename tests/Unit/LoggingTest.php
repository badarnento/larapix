<?php

declare(strict_types=1);

use Larapix\Core\Application\ConfigRepository;
use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Contracts\AuthenticatableInterface;
use Larapix\Core\Http\RequestContext;
use Larapix\Core\Services\LoggerFactory;
use Larapix\Core\Services\RequestContextProcessor;
use Larapix\Core\Services\SensitiveDataRedactor;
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
        'larapix-test',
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
        'app' => ['name' => 'Larapix'],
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
