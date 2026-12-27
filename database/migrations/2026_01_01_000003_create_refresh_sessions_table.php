<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Larapix\Core\Database\Migration;
use Larapix\Core\Database\SchemaResolver;

return new class extends Migration {
    public function up(): void
    {
        $this->ensureSchema(SchemaResolver::CREDENTIALS);

        $usersTable = $this->table(SchemaResolver::CREDENTIALS, 'users');
        $refreshSessionsTable = $this->table(SchemaResolver::CREDENTIALS, 'refresh_sessions');

        $this->schema()->create($refreshSessionsTable, static function (Blueprint $table) use ($usersTable): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('session_id', 36)->unique();
            $table->string('token_hash', 64)->unique();
            $table->string('previous_token_hash', 64)->nullable()->index();
            $table->timestamp('rotated_at')->nullable();
            $table->string('access_token_hash', 64)->index();
            $table->timestamp('expires_at')->index();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();

            $table->foreign('user_id')
                ->references('id')
                ->on($usersTable)
                ->onDelete('cascade');

            $table->index(['user_id', 'revoked_at'], 'idx_refresh_sessions_user_revoked');
            $table->index(['session_id', 'user_id', 'access_token_hash'], 'idx_refresh_sessions_access_lookup');
        });
    }

    public function down(): void
    {
        $this->schema()->dropIfExists($this->table(SchemaResolver::CREDENTIALS, 'refresh_sessions'));
    }
};
