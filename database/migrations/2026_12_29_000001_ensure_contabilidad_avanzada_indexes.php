<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ctb_meses')) {
            try {
                Schema::table('ctb_meses', function (Blueprint $table) {
                    $table->index(['anio', 'mes', 'estado'], 'idx_ctb_meses_anio_mes_est');
                });
            } catch (\Throwable $e) {
                // Índice ya existente en BD destino
            }
        }

        if (Schema::hasTable('ctb_diario')) {
            Schema::table('ctb_diario', function (Blueprint $table) {
                if (!Schema::hasColumn('ctb_diario', 'fuente_fondo_id')) {
                    $table->unsignedBigInteger('fuente_fondo_id')->nullable()->after('sucursal_id');
                }
                if (!Schema::hasColumn('ctb_diario', 'centro_costo_sucursal_id')) {
                    $table->unsignedBigInteger('centro_costo_sucursal_id')->nullable()->after('fuente_fondo_id');
                }
            });

            try {
                Schema::table('ctb_diario', function (Blueprint $table) {
                    $table->index(['fuente_fondo_id', 'centro_costo_sucursal_id'], 'idx_ctb_diario_ff_cc');
                });
            } catch (\Throwable $e) {
                // Índice ya existente en BD destino
            }
        }

        if (Schema::hasTable('ctb_fuentes_fondos') && DB::table('ctb_fuentes_fondos')->count() === 0) {
            DB::table('ctb_fuentes_fondos')->insert([
                'codigo' => 'PROPIO',
                'nombre' => 'Capital Propio',
                'tipo' => 'PROPIO',
                'descripcion' => 'Recursos propios de la empresa',
                'activo' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ctb_meses')) {
            try {
                Schema::table('ctb_meses', function (Blueprint $table) {
                    $table->dropIndex('idx_ctb_meses_anio_mes_est');
                });
            } catch (\Throwable $e) {
            }
        }

        if (Schema::hasTable('ctb_diario')) {
            try {
                Schema::table('ctb_diario', function (Blueprint $table) {
                    $table->dropIndex('idx_ctb_diario_ff_cc');
                });
            } catch (\Throwable $e) {
            }
        }
    }
};
