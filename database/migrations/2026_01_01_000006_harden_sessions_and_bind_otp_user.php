<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Larapix\Core\Database\Migration;
use Larapix\Core\Database\SchemaResolver;

return new class extends Migration {
    public function up(): void
    {
        $this->ensureSchema(SchemaResolver::CREDENTIALS);

        $refreshSessionsTable = $this->table(SchemaResolver::CREDENTIALS, 'refresh_sessions');
        $otpsTable = $this->table(SchemaResolver::CREDENTIALS, 'auth_otps');
        $nowSql = gmdate('Y-m-d H:i:s');

        // Revoke any legacy active sessions that predate absolute_expires_at so they cannot
        // persist indefinitely across idle refreshes after upgrading.
        $this->db()
            ->table($refreshSessionsTable)
            ->whereNull('revoked_at')
            ->whereNull('absolute_expires_at')
            ->update([
                'revoked_at' => $nowSql,
                'updated_at' => $nowSql,
            ]);

        // Purge any pre-existing unbound OTP challenges before binding OTP rows to user_id.
        $this->db()->table($otpsTable)->delete();

        $this->schema()->table($otpsTable, static function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable();
            $table->index('user_id', 'idx_auth_otps_user_id');
        });
    }

    public function down(): void
    {
        $otpsTable = $this->table(SchemaResolver::CREDENTIALS, 'auth_otps');

        $this->schema()->table($otpsTable, static function (Blueprint $table): void {
            $table->dropIndex('idx_auth_otps_user_id');
            $table->dropColumn('user_id');
        });
    }
};
