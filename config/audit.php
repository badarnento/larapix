<?php

declare(strict_types=1);

use Larapix\Core\Application\Env;

return [
    /*
    |--------------------------------------------------------------------------
    | Audit Trails Storage & Table Naming
    |--------------------------------------------------------------------------
    |
    | By default, `audit_outbox` and `audit_trails` live in the default schema
    | without requiring a separate database or schema. Set AUDIT_DB_SCHEMA
    | (e.g. "system" or "audit") on PostgreSQL when logical schema isolation
    | or future archival partitioning is desired.
    |
    */
    'connection' => Env::nullableString('AUDIT_DB_CONNECTION'),

    'schema' => Env::nullableString('AUDIT_DB_SCHEMA'),

    'outbox_table' => Env::string('AUDIT_OUTBOX_TABLE', 'audit_outbox'),

    'trails_table' => Env::string('AUDIT_TRAILS_TABLE', 'audit_trails'),

    /*
    |--------------------------------------------------------------------------
    | Transactional Outbox Enforcement
    |--------------------------------------------------------------------------
    |
    | When true (default), audited Eloquent mutations on opt-in modules MUST
    | execute inside an active database transaction (transactionLevel() > 0)
    | so business SQL cannot commit without its matching `audit_outbox` row.
    |
    */
    'require_transaction' => Env::bool('AUDIT_REQUIRE_TRANSACTION', true),

    /*
    |--------------------------------------------------------------------------
    | Asynchronous Transactional Outbox Worker Settings
    |--------------------------------------------------------------------------
    |
    | Pending audit events are durably stored in `audit_outbox` inside the same
    | database transaction as the business mutation and delivered asynchronously
    | to `audit_trails` by `php artisan audit:work`.
    |
    */
    'worker' => [
        'batch_size' => max(1, Env::int('AUDIT_WORKER_BATCH_SIZE', 100)),
        'max_attempts' => max(1, Env::int('AUDIT_OUTBOX_MAX_ATTEMPTS', 5)),
        'retry_backoff_seconds' => max(1, Env::int('AUDIT_OUTBOX_RETRY_BACKOFF_SECONDS', 30)),
        'lock_timeout_seconds' => max(10, Env::int('AUDIT_OUTBOX_LOCK_TIMEOUT_SECONDS', 120)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Retention & Cleanup
    |--------------------------------------------------------------------------
    */
    'retention_days' => max(1, Env::int('AUDIT_RETENTION_DAYS', 90)),

    'outbox_retention_days' => max(1, Env::int('AUDIT_OUTBOX_RETENTION_DAYS', 7)),

    /*
    |--------------------------------------------------------------------------
    | Global Sensitive Attribute Exclusions (Always Enforced)
    |--------------------------------------------------------------------------
    |
    | Merged automatically with each module's `audit_exclude` manifest list and
    | `logging.redacted_keys`. These attributes must NEVER enter `audit_outbox`
    | or `audit_trails`.
    |
    */
    'global_exclude' => [
        'password',
        'password_hash',
        'password_confirmation',
        'current_password',
        'new_password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'token',
        'access_token',
        'access_token_hash',
        'refresh_token',
        'token_hash',
        'previous_token_hash',
        'otp',
        'otp_code',
        'otp_hash',
        'cookie',
        'set-cookie',
        'authorization',
        'api_key',
        'x-api-key',
        'secret',
        'jwt_secret',
        'app_key',
        'turnstile_token',
    ],
];
