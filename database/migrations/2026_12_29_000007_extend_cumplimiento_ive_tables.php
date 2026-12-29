<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Evidencias adjuntas para expedientes RTS
        if (!Schema::hasTable('cumplimiento_rts_evidencias')) {
            Schema::create('cumplimiento_rts_evidencias', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('rts_id');
                $table->string('nombre_archivo', 200);
                $table->string('ruta', 255);
                $table->string('mime', 100)->nullable();
                $table->unsignedBigInteger('tamano_bytes')->nullable();
                $table->string('descripcion', 255)->nullable();
                $table->unsignedBigInteger('subido_por')->nullable();
                $table->timestamps();

                $table->index('rts_id', 'idx_rts_evid_rts');
            });
        }

        // 2. Extender cumplimiento_rts
        if (Schema::hasTable('cumplimiento_rts')) {
            Schema::table('cumplimiento_rts', function (Blueprint $table) {
                if (!Schema::hasColumn('cumplimiento_rts', 'resuelto_por')) {
                    $table->unsignedBigInteger('resuelto_por')->nullable();
                }
                if (!Schema::hasColumn('cumplimiento_rts', 'resuelto_en')) {
                    $table->timestamp('resuelto_en')->nullable();
                }
                if (!Schema::hasColumn('cumplimiento_rts', 'observacion_cierre')) {
                    $table->text('observacion_cierre')->nullable();
                }
                if (!Schema::hasColumn('cumplimiento_rts', 'numero_reporte_ive')) {
                    $table->string('numero_reporte_ive', 80)->nullable();
                }
            });
        }

        // 3. Extender cumplimiento_estados_patrimoniales
        if (Schema::hasTable('cumplimiento_estados_patrimoniales')) {
            Schema::table('cumplimiento_estados_patrimoniales', function (Blueprint $table) {
                if (!Schema::hasColumn('cumplimiento_estados_patrimoniales', 'sucursal_id')) {
                    $table->unsignedBigInteger('sucursal_id')->nullable();
                }
                if (!Schema::hasColumn('cumplimiento_estados_patrimoniales', 'es_directivo')) {
                    $table->boolean('es_directivo')->default(false);
                }
                if (!Schema::hasColumn('cumplimiento_estados_patrimoniales', 'es_pep')) {
                    $table->boolean('es_pep')->default(false);
                }
                if (!Schema::hasColumn('cumplimiento_estados_patrimoniales', 'detalle_activos_json')) {
                    $table->longText('detalle_activos_json')->nullable();
                }
                if (!Schema::hasColumn('cumplimiento_estados_patrimoniales', 'detalle_pasivos_json')) {
                    $table->longText('detalle_pasivos_json')->nullable();
                }
                if (!Schema::hasColumn('cumplimiento_estados_patrimoniales', 'fecha_declaracion')) {
                    $table->date('fecha_declaracion')->nullable();
                }
            });
        }

        // 4. Asegurar columnas PEP/CPE en clientes
        if (Schema::hasTable('clientes')) {
            Schema::table('clientes', function (Blueprint $table) {
                if (!Schema::hasColumn('clientes', 'es_pep')) {
                    $table->boolean('es_pep')->default(false);
                }
                if (!Schema::hasColumn('clientes', 'es_cpe')) {
                    $table->boolean('es_cpe')->default(false);
                }
                if (!Schema::hasColumn('clientes', 'cargo_pep_cpe')) {
                    $table->string('cargo_pep_cpe', 180)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cumplimiento_rts_evidencias');

        if (Schema::hasTable('cumplimiento_rts')) {
            Schema::table('cumplimiento_rts', function (Blueprint $table) {
                foreach (['resuelto_por', 'resuelto_en', 'observacion_cierre', 'numero_reporte_ive'] as $col) {
                    if (Schema::hasColumn('cumplimiento_rts', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('cumplimiento_estados_patrimoniales')) {
            Schema::table('cumplimiento_estados_patrimoniales', function (Blueprint $table) {
                foreach (['sucursal_id', 'es_directivo', 'es_pep', 'detalle_activos_json', 'detalle_pasivos_json', 'fecha_declaracion'] as $col) {
                    if (Schema::hasColumn('cumplimiento_estados_patrimoniales', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
