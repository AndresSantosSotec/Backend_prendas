<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('banco_movimientos')) {
            Schema::table('banco_movimientos', function (Blueprint $table) {
                if (!Schema::hasColumn('banco_movimientos', 'origen_fondos')) {
                    $table->string('origen_fondos', 30)->nullable();
                }
                if (!Schema::hasColumn('banco_movimientos', 'caja_movimiento_id')) {
                    $table->unsignedBigInteger('caja_movimiento_id')->nullable();
                }
                if (!Schema::hasColumn('banco_movimientos', 'boveda_movimiento_id')) {
                    $table->unsignedBigInteger('boveda_movimiento_id')->nullable();
                }
                if (!Schema::hasColumn('banco_movimientos', 'fecha_bancaria')) {
                    $table->date('fecha_bancaria')->nullable();
                }
                if (!Schema::hasColumn('banco_movimientos', 'entregado_por')) {
                    $table->unsignedBigInteger('entregado_por')->nullable();
                }
                if (!Schema::hasColumn('banco_movimientos', 'entregado_en')) {
                    $table->timestamp('entregado_en')->nullable();
                }
            });
        }

        if (Schema::hasTable('banco_cheques_recibidos')) {
            Schema::table('banco_cheques_recibidos', function (Blueprint $table) {
                if (!Schema::hasColumn('banco_cheques_recibidos', 'cuenta_contrapartida_id')) {
                    $table->unsignedBigInteger('cuenta_contrapartida_id')->nullable();
                }
            });
        }

        // Semilla inicial de bancos principales de Guatemala solo si el catálogo está vacío
        if (Schema::hasTable('tb_bancos') && DB::table('tb_bancos')->count() === 0) {
            $ahora = now();
            $bancos = [
                ['nombre' => 'Banco Industrial', 'abreviatura' => 'BI', 'codigo_local' => '001', 'codigo_swift' => 'INDLGTGC'],
                ['nombre' => 'Banco de Desarrollo Rural', 'abreviatura' => 'BR', 'codigo_local' => '002', 'codigo_swift' => 'BRURGTGC'],
                ['nombre' => 'Banco G&T Continental', 'abreviatura' => 'GYT', 'codigo_local' => '003', 'codigo_swift' => 'GTCOGTGC'],
                ['nombre' => 'Banco Agromercantil', 'abreviatura' => 'BAM', 'codigo_local' => '004', 'codigo_swift' => 'AGRCGTGC'],
                ['nombre' => 'BAC Credomatic', 'abreviatura' => 'BAC', 'codigo_local' => '005', 'codigo_swift' => 'AMCNGTGC'],
                ['nombre' => 'Banco Promerica', 'abreviatura' => 'PRO', 'codigo_local' => '006', 'codigo_swift' => 'PROMGTGC'],
                ['nombre' => 'Banco de los Trabajadores', 'abreviatura' => 'BTR', 'codigo_local' => '007', 'codigo_swift' => 'BTRAGTGC'],
            ];

            foreach ($bancos as $b) {
                DB::table('tb_bancos')->insert([
                    'nombre' => $b['nombre'],
                    'abreviatura' => $b['abreviatura'],
                    'codigo_local' => $b['codigo_local'],
                    'codigo_swift' => $b['codigo_swift'],
                    'activo' => true,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('banco_movimientos')) {
            Schema::table('banco_movimientos', function (Blueprint $table) {
                $cols = [
                    'origen_fondos',
                    'caja_movimiento_id',
                    'boveda_movimiento_id',
                    'fecha_bancaria',
                    'entregado_por',
                    'entregado_en',
                ];
                foreach ($cols as $col) {
                    if (Schema::hasColumn('banco_movimientos', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('banco_cheques_recibidos') && Schema::hasColumn('banco_cheques_recibidos', 'cuenta_contrapartida_id')) {
            Schema::table('banco_cheques_recibidos', function (Blueprint $table) {
                $table->dropColumn('cuenta_contrapartida_id');
            });
        }
    }
};
