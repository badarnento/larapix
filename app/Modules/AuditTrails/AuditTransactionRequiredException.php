<?php

declare(strict_types=1);

namespace App\Modules\AuditTrails;

use RuntimeException;

/**
 * Thrown before executing business SQL when an audit-enabled model mutates outside
 * an active database transaction (preserving strict Transactional Outbox atomicity).
 */
final class AuditTransactionRequiredException extends RuntimeException
{
    public static function forMutation(string $module, string $modelClass, string $event): self
    {
        return new self(sprintf(
            'Audited mutation "%s" on %s (module "%s") must execute inside an active database transaction to guarantee Transactional Outbox atomicity.',
            $event,
            $modelClass,
            $module,
        ));
    }
}
