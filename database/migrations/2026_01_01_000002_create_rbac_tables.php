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
        $rolesTable = $this->table(SchemaResolver::CREDENTIALS, 'roles');
        $permissionsTable = $this->table(SchemaResolver::CREDENTIALS, 'permissions');
        $rolePermissionsTable = $this->table(SchemaResolver::CREDENTIALS, 'role_permissions');
        $userRolesTable = $this->table(SchemaResolver::CREDENTIALS, 'user_roles');

        $this->schema()->create($rolesTable, static function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80)->unique();
            $table->string('slug', 80)->unique();
            $table->string('description', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $this->schema()->create($permissionsTable, static function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120)->unique();
            $table->string('slug', 120)->unique();
            $table->string('description', 255)->nullable();
            $table->timestamps();
        });

        $this->schema()->create($rolePermissionsTable, static function (Blueprint $table) use ($rolesTable, $permissionsTable): void {
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('permission_id');
            $table->timestamps();

            $table->primary(['role_id', 'permission_id']);

            $table->foreign('role_id')
                ->references('id')
                ->on($rolesTable)
                ->onDelete('cascade');

            $table->foreign('permission_id')
                ->references('id')
                ->on($permissionsTable)
                ->onDelete('cascade');
        });

        $this->schema()->create($userRolesTable, static function (Blueprint $table) use ($usersTable, $rolesTable): void {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('role_id');
            $table->timestamps();

            $table->primary(['user_id', 'role_id']);

            $table->foreign('user_id')
                ->references('id')
                ->on($usersTable)
                ->onDelete('cascade');

            $table->foreign('role_id')
                ->references('id')
                ->on($rolesTable)
                ->onDelete('cascade');
        });
    }

    public function down(): void
    {
        $this->schema()->dropIfExists($this->table(SchemaResolver::CREDENTIALS, 'user_roles'));
        $this->schema()->dropIfExists($this->table(SchemaResolver::CREDENTIALS, 'role_permissions'));
        $this->schema()->dropIfExists($this->table(SchemaResolver::CREDENTIALS, 'permissions'));
        $this->schema()->dropIfExists($this->table(SchemaResolver::CREDENTIALS, 'roles'));
    }
};
