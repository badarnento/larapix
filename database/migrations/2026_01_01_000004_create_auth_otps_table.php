<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Larapix\Core\Database\Migration;
use Larapix\Core\Database\SchemaResolver;

return new class extends Migration {
    public function up(): void
    {
        $this->ensureSchema(SchemaResolver::CREDENTIALS);

        $authOtpsTable = $this->table(SchemaResolver::CREDENTIALS, 'auth_otps');

        $this->schema()->create($authOtpsTable, static function (Blueprint $table): void {
            $table->id();
            $table->string('email_hash', 64)->unique();
            $table->string('otp_hash', 255);
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('expires_at')->index();
            $table->timestamp('resend_available_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        $this->schema()->dropIfExists($this->table(SchemaResolver::CREDENTIALS, 'auth_otps'));
    }
};
