<?php

declare(strict_types=1);

use Larapix\Core\Database\Migration;

return new class extends Migration {
    public function up(): void
    {
        $this->ensureAllSchemas();
    }

    public function down(): void
    {
        // Shared schemas (system, credentials, master) are preserved on rollback so
        // independent tables or objects outside Larapix's migrations are never dropped.
    }
};
