<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Larapix\Core\Database\Migration;
use Larapix\Core\Database\SchemaResolver;

return new class extends Migration {
    public function up(): void
    {
        $this->ensureSchema(SchemaResolver::SYSTEM);

        $settingsTable = $this->table(SchemaResolver::SYSTEM, 'system_settings');

        $this->schema()->create($settingsTable, static function (Blueprint $table): void {
            $table->id();
            $table->string('group', 64);
            $table->string('key', 120);
            $table->text('value')->nullable();
            $table->text('encrypted_value')->nullable();
            $table->string('value_type', 16)->default('string');
            $table->text('description')->nullable();
            $table->boolean('is_public')->default(false);
            $table->boolean('is_encrypted')->default(false);
            $table->unsignedInteger('revision')->default(1);
            $table->string('updated_by', 64)->nullable();
            $table->timestamps();

            $table->unique(['group', 'key'], 'uq_system_settings_group_key');
            $table->index(['is_public', 'group'], 'idx_system_settings_public_group');
        });
    }

    public function down(): void
    {
        $this->schema()->dropIfExists($this->table(SchemaResolver::SYSTEM, 'system_settings'));
    }
};
