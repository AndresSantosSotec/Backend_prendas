<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        // 1. Catálogo de roles (sistema + personalizados)
        if (!Schema::hasTable('roles')) {
            Schema::create('roles', function (Blueprint $table) {
                $table->id();
                $table->string('slug', 60)->unique();
                $table->string('nombre', 100);
                $table->string('descripcion', 255)->nullable();
                $table->boolean('es_sistema')->default(false);
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        // 2. Flexibilizar users.rol (quitar límite ENUM en MySQL) y agregar users.role_id
        if (Schema::hasTable('users')) {
            if ($driver === 'mysql' && Schema::hasColumn('users', 'rol')) {
                DB::statement("ALTER TABLE `users` MODIFY COLUMN `rol` VARCHAR(50) NOT NULL DEFAULT 'cajero'");
            }

            if (!Schema::hasColumn('users', 'role_id')) {
                Schema::table('users', function (Blueprint $table) {
                    $table->foreignId('role_id')
                        ->nullable()
                        ->after('rol')
                        ->constrained('roles')
                        ->nullOnDelete();
                });
            }
        }

        // 3. Catálogo canónico persistido (sincronizado desde PermissionRegistry)
        if (!Schema::hasTable('permisos_catalogo')) {
            Schema::create('permisos_catalogo', function (Blueprint $table) {
                $table->id();
                $table->string('key', 120)->unique();
                $table->string('modulo_key', 60)->index();
                $table->string('grupo', 80)->nullable();
                $table->string('tipo', 20)->default('accion'); // menu | accion | especial
                $table->string('label', 120);
                $table->string('descripcion', 255)->nullable();
                $table->json('niveles_validos');
                $table->json('descripciones_niveles')->nullable();
                $table->json('default_roles');
                $table->json('conflictos_segregacion')->nullable();
                $table->boolean('es_opt_in')->default(false);
                $table->timestamp('sincronizado_en')->nullable();
                $table->unsignedInteger('orden')->default(0);
                $table->timestamps();
            });
        }

        // 4. Permisos asignados a cada rol (Single-Level Enforcement por índice único)
        if (!Schema::hasTable('rol_permisos')) {
            Schema::create('rol_permisos', function (Blueprint $table) {
                $table->id();
                $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
                $table->string('permiso_key', 120)->index();
                $table->unsignedTinyInteger('nivel')->default(1);
                $table->timestamps();

                $table->unique(['role_id', 'permiso_key'], 'uq_rol_permisos_role_key');
            });
        }

        // 5. Overrides puntuales por usuario (ALLOW / DENY; DENY vence al rol)
        if (!Schema::hasTable('usuario_permisos_override')) {
            Schema::create('usuario_permisos_override', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('permiso_key', 120)->index();
                $table->string('modo', 10); // ALLOW | DENY
                $table->unsignedTinyInteger('nivel')->nullable();
                $table->string('motivo', 255)->nullable();
                $table->foreignId('autorizado_por')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['user_id', 'permiso_key'], 'uq_usr_perm_ovr_user_key');
            });
        }

        // 6. Capa 4 — Permisos de acceso a datos (opt-in por tipo de recurso)
        if (!Schema::hasTable('permisos_datos')) {
            Schema::create('permisos_datos', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('tipo_permiso', 40); // categoria_prenda | plan_interes | sucursal | cuenta_bancaria | asesor_valuador
                $table->string('recurso_id', 60);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['user_id', 'tipo_permiso', 'recurso_id'], 'uq_perm_datos_usr_tipo_rec');
                $table->index(['user_id', 'tipo_permiso'], 'idx_perm_datos_usr_tipo');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('permisos_datos');
        Schema::dropIfExists('usuario_permisos_override');
        Schema::dropIfExists('rol_permisos');
        Schema::dropIfExists('permisos_catalogo');

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'role_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropConstrainedForeignId('role_id');
            });
        }

        Schema::dropIfExists('roles');
    }
};
