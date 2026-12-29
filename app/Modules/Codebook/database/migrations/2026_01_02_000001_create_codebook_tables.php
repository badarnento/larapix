<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Larapix\Core\Database\Migration;
use Larapix\Core\Database\SchemaResolver;

return new class extends Migration {
    public function up(): void
    {
        $this->ensureSchema(SchemaResolver::SYSTEM);

        $setsTable = $this->table(SchemaResolver::SYSTEM, 'codebook_sets');
        $itemsTable = $this->table(SchemaResolver::SYSTEM, 'codebook_items');

        $this->schema()->create($setsTable, static function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64)->unique('uq_codebook_sets_code');
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true)->index('idx_codebook_sets_active');
            $table->text('metadata')->nullable();
            $table->timestamps();
        });

        $this->schema()->create($itemsTable, static function (Blueprint $table) use ($setsTable): void {
            $table->id();
            $table->unsignedBigInteger('set_id');
            $table->string('code', 64);
            $table->string('label', 150);
            $table->text('description')->nullable();
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->text('metadata')->nullable();
            $table->timestamps();

            $table->unique(['set_id', 'code'], 'uq_codebook_items_set_code');
            $table->index(['set_id', 'is_active', 'sort_order', 'code'], 'idx_codebook_items_lookup');
            $table->foreign('set_id', 'fk_codebook_items_set_id')
                ->references('id')
                ->on($setsTable)
                ->onDelete('cascade');
        });
    }

    public function down(): void
    {
        $this->schema()->dropIfExists($this->table(SchemaResolver::SYSTEM, 'codebook_items'));
        $this->schema()->dropIfExists($this->table(SchemaResolver::SYSTEM, 'codebook_sets'));
    }
};
