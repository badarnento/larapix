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
        $historyTable = $this->table(SchemaResolver::CREDENTIALS, 'refresh_token_history');

        $this->schema()->table($refreshSessionsTable, static function (Blueprint $table): void {
            $table->unsignedInteger('generation')->default(1);
            $table->timestamp('absolute_expires_at')->nullable();
            $table->index('absolute_expires_at', 'idx_refresh_sessions_absolute_expires_at');
        });

        $this->schema()->create($historyTable, static function (Blueprint $table) use ($refreshSessionsTable): void {
            $table->id();
            $table->string('session_id', 36)->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('token_hash', 64)->unique();
            $table->unsignedInteger('generation');
            $table->timestamp('consumed_at')->index();
            $table->timestamp('expires_at')->index();

            $table->foreign('session_id')
                ->references('session_id')
                ->on($refreshSessionsTable)
                ->onDelete('cascade');

            $table->index(['session_id', 'generation'], 'idx_refresh_token_history_session_gen');
        });
    }

    public function down(): void
    {
        $refreshSessionsTable = $this->table(SchemaResolver::CREDENTIALS, 'refresh_sessions');
        $historyTable = $this->table(SchemaResolver::CREDENTIALS, 'refresh_token_history');

        $this->schema()->dropIfExists($historyTable);

        $this->schema()->table($refreshSessionsTable, static function (Blueprint $table): void {
            $table->dropIndex('idx_refresh_sessions_absolute_expires_at');
            $table->dropColumn(['generation', 'absolute_expires_at']);
        });
    }
};
