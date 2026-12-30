<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Larapix\Core\Database\Migration;
use Larapix\Core\Database\SchemaResolver;

return new class extends Migration {
    public function up(): void
    {
        $this->ensureSchema(SchemaResolver::SYSTEM);

        $jobsTable = $this->table(SchemaResolver::SYSTEM, 'queue_jobs');
        $failedTable = $this->table(SchemaResolver::SYSTEM, 'queue_failed_jobs');

        $this->schema()->create($jobsTable, static function (Blueprint $table): void {
            $table->id();
            $table->string('queue', 64)->default('default');
            $table->string('job_class', 255);
            $table->text('payload');
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('max_attempts')->default(3);
            $table->timestamp('available_at');
            $table->timestamp('locked_at')->nullable();
            $table->string('locked_by', 64)->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->index(['queue', 'status', 'available_at', 'id'], 'idx_queue_jobs_claim');
            $table->index(['status', 'locked_at'], 'idx_queue_jobs_lease');
        });

        $this->schema()->create($failedTable, static function (Blueprint $table): void {
            $table->id();
            $table->string('queue', 64)->default('default')->index('idx_queue_failed_queue');
            $table->string('job_class', 255);
            $table->text('payload');
            $table->text('error');
            $table->timestamp('failed_at')->index('idx_queue_failed_at');
        });
    }

    public function down(): void
    {
        $this->schema()->dropIfExists($this->table(SchemaResolver::SYSTEM, 'queue_failed_jobs'));
        $this->schema()->dropIfExists($this->table(SchemaResolver::SYSTEM, 'queue_jobs'));
    }
};
