<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('af_activos')) {
            Schema::table('af_activos', function (Blueprint $table) {
                if (!Schema::hasColumn('af_activos', 'foto_path')) {
                    $table->string('foto_path', 255)->nullable();
                }
            });
        }

        if (Schema::hasTable('af_bandeja_pendientes')) {
            Schema::table('af_bandeja_pendientes', function (Blueprint $table) {
                if (!Schema::hasColumn('af_bandeja_pendientes', 'motivo_descarte')) {
                    $table->string('motivo_descarte', 255)->nullable();
                }
                if (!Schema::hasColumn('af_bandeja_pendientes', 'descartado_por')) {
                    $table->unsignedBigInteger('descartado_por')->nullable();
                }
                if (!Schema::hasColumn('af_bandeja_pendientes', 'descartado_en')) {
                    $table->timestamp('descartado_en')->nullable();
                }
            });
        }

        if (Schema::hasTable('af_depreciaciones')) {
            Schema::table('af_depreciaciones', function (Blueprint $table) {
                if (!Schema::hasColumn('af_depreciaciones', 'bloque')) {
                    $table->string('bloque', 20)->default('mensual');
                }
            });
        }

        if (Schema::hasTable('af_movimientos')) {
            Schema::table('af_movimientos', function (Blueprint $table) {
                if (!Schema::hasColumn('af_movimientos', 'diario_id')) {
                    $table->unsignedBigInteger('diario_id')->nullable();
                }
                if (!Schema::hasColumn('af_movimientos', 'sucursal_destino_id')) {
                    $table->unsignedBigInteger('sucursal_destino_id')->nullable();
                }
            });
        }

        // Semilla fiscal Decreto 10-2012 Art. 27 Guatemala si la tabla está vacía
        if (Schema::hasTable('af_categorias') && DB::table('af_categorias')->count() === 0) {
            $ahora = now();
            $defaults = [
                ['nombre' => 'Edificios e Instalaciones', 'prefijo' => 'AF-EDI', 'porcentaje_depreciacion_anual' => 5.00],
                ['nombre' => 'Mobiliario, Equipo y Vitrinas', 'prefijo' => 'AF-MOB', 'porcentaje_depreciacion_anual' => 20.00],
                ['nombre' => 'Maquinaria, Bóvedas y Vehículos', 'prefijo' => 'AF-MAQ', 'porcentaje_depreciacion_anual' => 20.00],
                ['nombre' => 'Herramientas y Básculas', 'prefijo' => 'AF-HER', 'porcentaje_depreciacion_anual' => 25.00],
                ['nombre' => 'Equipo de Cómputo y CCTV', 'prefijo' => 'AF-COM', 'porcentaje_depreciacion_anual' => 33.33],
                ['nombre' => 'Terrenos (No Depreciable)', 'prefijo' => 'AF-TER', 'porcentaje_depreciacion_anual' => 0.00],
            ];
            foreach ($defaults as $d) {
                DB::table('af_categorias')->insert(array_merge($d, [
                    'activo' => true,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]));
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('af_movimientos')) {
            Schema::table('af_movimientos', function (Blueprint $table) {
                foreach (['diario_id', 'sucursal_destino_id'] as $col) {
                    if (Schema::hasColumn('af_movimientos', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('af_depreciaciones') && Schema::hasColumn('af_depreciaciones', 'bloque')) {
            Schema::table('af_depreciaciones', function (Blueprint $table) {
                $table->dropColumn('bloque');
            });
        }

        if (Schema::hasTable('af_bandeja_pendientes')) {
            Schema::table('af_bandeja_pendientes', function (Blueprint $table) {
                foreach (['motivo_descarte', 'descartado_por', 'descartado_en'] as $col) {
                    if (Schema::hasColumn('af_bandeja_pendientes', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('af_activos') && Schema::hasColumn('af_activos', 'foto_path')) {
            Schema::table('af_activos', function (Blueprint $table) {
                $table->dropColumn('foto_path');
            });
        }
    }
};
