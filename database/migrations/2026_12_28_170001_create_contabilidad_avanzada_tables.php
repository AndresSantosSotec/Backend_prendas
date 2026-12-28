<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Cierres y Apertura de Meses Contables (por defecto todo mes no registrado está ABIERTO)
        if (!Schema::hasTable('ctb_meses')) {
            Schema::create('ctb_meses', function (Blueprint $table) {
                $table->id();
                $table->unsignedSmallInteger('anio');
                $table->unsignedTinyInteger('mes');
                $table->unsignedBigInteger('sucursal_id')->nullable();
                $table->enum('estado', ['ABIERTO', 'CERRADO'])->default('ABIERTO');
                $table->unsignedBigInteger('cerrado_por')->nullable();
                $table->timestamp('cerrado_en')->nullable();
                $table->unsignedBigInteger('reabierto_por')->nullable();
                $table->timestamp('reabierto_en')->nullable();
                $table->string('motivo_reapertura', 255)->nullable();
                $table->timestamps();

                $table->unique(['anio', 'mes', 'sucursal_id'], 'uk_ctb_meses_periodo_suc');
            });
        }

        // 2. Fuentes de Fondos (capital propio, líneas bancarias, inversionistas)
        if (!Schema::hasTable('ctb_fuentes_fondos')) {
            Schema::create('ctb_fuentes_fondos', function (Blueprint $table) {
                $table->id();
                $table->string('codigo', 30)->unique();
                $table->string('nombre', 120);
                $table->enum('tipo', ['PROPIO', 'BANCARIO', 'INVERSIONISTA', 'OTRO'])->default('PROPIO');
                $table->string('descripcion', 255)->nullable();
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        // 3. Columnas opcionales en ctb_diario (sin afectar registros existentes)
        if (Schema::hasTable('ctb_diario')) {
            Schema::table('ctb_diario', function (Blueprint $table) {
                if (!Schema::hasColumn('ctb_diario', 'fuente_fondo_id')) {
                    $table->unsignedBigInteger('fuente_fondo_id')->nullable()->after('sucursal_id');
                }
                if (!Schema::hasColumn('ctb_diario', 'centro_costo_sucursal_id')) {
                    $table->unsignedBigInteger('centro_costo_sucursal_id')->nullable()->after('fuente_fondo_id');
                }
            });
        }

        // 4. Plantillas de Partidas Semiautomáticas
        if (!Schema::hasTable('ctb_plantillas_poliza')) {
            Schema::create('ctb_plantillas_poliza', function (Blueprint $table) {
                $table->id();
                $table->string('nombre', 140);
                $table->string('descripcion', 255)->nullable();
                $table->unsignedBigInteger('tipo_poliza_id')->nullable();
                $table->unsignedBigInteger('fuente_fondo_id')->nullable();
                $table->boolean('activo')->default(true);
                $table->unsignedBigInteger('creado_por')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('ctb_plantillas_poliza_detalles')) {
            Schema::create('ctb_plantillas_poliza_detalles', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('plantilla_id');
                $table->unsignedBigInteger('cuenta_contable_id');
                $table->enum('naturaleza', ['DEBE', 'HABER']);
                $table->decimal('porcentaje', 6, 2)->default(100.00);
                $table->string('concepto_linea', 200)->nullable();
                $table->timestamps();

                $table->index('plantilla_id', 'idx_ctb_plant_det_plantilla');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ctb_plantillas_poliza_detalles');
        Schema::dropIfExists('ctb_plantillas_poliza');
        Schema::dropIfExists('ctb_fuentes_fondos');
        Schema::dropIfExists('ctb_meses');
    }
};
