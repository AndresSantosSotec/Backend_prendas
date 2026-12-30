<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CONFIGS = [
        [
            'clave' => 'sistema_suspendido',
            'valor' => 'false',
            'tipo' => 'boolean',
            'grupo' => 'sistema_control',
            'descripcion' => 'Suspende inmediatamente el acceso al sistema para todos los usuarios excepto SuperAdmin.',
            'editable_por_usuario' => true,
        ],
        [
            'clave' => 'sistema_vence_el',
            'valor' => '',
            'tipo' => 'string',
            'grupo' => 'sistema_control',
            'descripcion' => 'Fecha límite de vigencia (YYYY-MM-DD). Pasada esta fecha el sistema se suspende automáticamente.',
            'editable_por_usuario' => true,
        ],
        [
            'clave' => 'sistema_suspension_motivo',
            'valor' => 'El servicio se encuentra temporalmente suspendido por saldo pendiente. Contacta a soporte para reactivarlo.',
            'tipo' => 'string',
            'grupo' => 'sistema_control',
            'descripcion' => 'Mensaje mostrado en pantalla cuando el sistema está suspendido.',
            'editable_por_usuario' => true,
        ],
        [
            'clave' => 'sistema_suspension_contacto',
            'valor' => '',
            'tipo' => 'string',
            'grupo' => 'sistema_control',
            'descripcion' => 'Número de WhatsApp o teléfono de soporte/cobros mostrado durante la suspensión.',
            'editable_por_usuario' => true,
        ],
    ];

    public function up(): void
    {
        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                if (!Schema::hasColumn('users', 'es_temporal')) {
                    $table->boolean('es_temporal')->default(false)->after('activo');
                }
                if (!Schema::hasColumn('users', 'expira_en')) {
                    $table->timestamp('expira_en')->nullable()->after('es_temporal');
                }
                if (!Schema::hasColumn('users', 'auto_eliminar_al_expirar')) {
                    $table->boolean('auto_eliminar_al_expirar')->default(false)->after('expira_en');
                }
                if (!Schema::hasColumn('users', 'motivo_temporal')) {
                    $table->string('motivo_temporal', 180)->nullable()->after('auto_eliminar_al_expirar');
                }
                if (!Schema::hasColumn('users', 'expirado_en')) {
                    $table->timestamp('expirado_en')->nullable()->after('motivo_temporal');
                }
            });

            try {
                Schema::table('users', function (Blueprint $table) {
                    $table->index(['es_temporal', 'expira_en', 'activo'], 'idx_users_temporal_exp');
                });
            } catch (\Throwable) {
                // Índice ya existente
            }
        }

        if (Schema::hasTable('configuraciones_sistema')) {
            $now = now();
            foreach (self::CONFIGS as $cfg) {
                if (!DB::table('configuraciones_sistema')->where('clave', $cfg['clave'])->exists()) {
                    DB::table('configuraciones_sistema')->insert(array_merge($cfg, [
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]));
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('configuraciones_sistema')) {
            DB::table('configuraciones_sistema')
                ->whereIn('clave', array_column(self::CONFIGS, 'clave'))
                ->delete();
        }

        if (Schema::hasTable('users')) {
            try {
                Schema::table('users', function (Blueprint $table) {
                    $table->dropIndex('idx_users_temporal_exp');
                });
            } catch (\Throwable) {
            }

            Schema::table('users', function (Blueprint $table) {
                foreach (['expirado_en', 'motivo_temporal', 'auto_eliminar_al_expirar', 'expira_en', 'es_temporal'] as $col) {
                    if (Schema::hasColumn('users', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
