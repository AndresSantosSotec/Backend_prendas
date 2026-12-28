<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ==================== FASE 5: NÓMINAS / RRHH GUATEMALA ====================
        if (!Schema::hasTable('nom_departamentos')) {
            Schema::create('nom_departamentos', function (Blueprint $table) {
                $table->id();
                $table->string('codigo', 30)->unique();
                $table->string('nombre', 120);
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('nom_empleados')) {
            Schema::create('nom_empleados', function (Blueprint $table) {
                $table->id();
                $table->string('codigo_empleado', 30)->unique();
                $table->string('nombres', 120);
                $table->string('apellidos', 120);
                $table->string('dpi', 30)->nullable();
                $table->string('nit', 30)->nullable();
                $table->string('numero_igss', 40)->nullable();
                $table->string('puesto', 120);
                $table->unsignedBigInteger('departamento_id')->nullable();
                $table->unsignedBigInteger('sucursal_id')->nullable();
                $table->enum('jornada', ['DIURNO', 'MIXTO', 'NOCTURNO'])->default('DIURNO');
                $table->enum('regimen_igss', ['GENERAL', 'SOLO_EMA', 'EXENTO'])->default('GENERAL');
                $table->decimal('salario_base', 14, 2);
                $table->decimal('bonificacion_incentivo', 14, 2)->default(250.00);
                $table->enum('anticipo_modo', ['HEREDA', 'NINGUNO', 'PORCENTAJE', 'MONTO'])->default('HEREDA');
                $table->decimal('anticipo_valor', 14, 2)->default(0.00);
                $table->string('banco_nombre', 80)->nullable();
                $table->string('cuenta_bancaria', 60)->nullable();
                $table->date('fecha_ingreso');
                $table->date('fecha_baja')->nullable();
                $table->boolean('es_pep')->default(false);
                $table->boolean('es_directivo')->default(false);
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('nom_periodos')) {
            Schema::create('nom_periodos', function (Blueprint $table) {
                $table->id();
                $table->unsignedSmallInteger('anio');
                $table->unsignedTinyInteger('mes');
                $table->enum('tipo', ['ANTICIPO', 'MENSUAL', 'AGUINALDO', 'BONO14', 'FINIQUITO'])->default('MENSUAL');
                $table->date('fecha_inicio');
                $table->date('fecha_fin');
                $table->enum('estado', ['ABIERTO', 'CERRADO'])->default('ABIERTO');
                $table->unsignedBigInteger('diario_id')->nullable();
                $table->unsignedBigInteger('cerrado_por')->nullable();
                $table->timestamp('cerrado_en')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('nom_planilla_detalles')) {
            Schema::create('nom_planilla_detalles', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('periodo_id');
                $table->unsignedBigInteger('empleado_id');
                $table->decimal('salario_ordinario', 14, 2)->default(0.00);
                $table->decimal('horas_extra_monto', 14, 2)->default(0.00);
                $table->decimal('bonificacion_incentivo', 14, 2)->default(0.00);
                $table->decimal('otros_ingresos', 14, 2)->default(0.00);
                $table->decimal('total_devengado', 14, 2)->default(0.00);
                $table->decimal('igss_laboral', 14, 2)->default(0.00);
                $table->decimal('isr_mensual', 14, 2)->default(0.00);
                $table->decimal('anticipo_descontado', 14, 2)->default(0.00);
                $table->decimal('otros_descuentos', 14, 2)->default(0.00);
                $table->decimal('total_deducciones', 14, 2)->default(0.00);
                $table->decimal('salario_neto', 14, 2)->default(0.00);
                $table->decimal('igss_patronal', 14, 2)->default(0.00);
                $table->decimal('irtra', 14, 2)->default(0.00);
                $table->decimal('intecap', 14, 2)->default(0.00);
                $table->decimal('complemento_igss', 14, 2)->default(0.00);
                $table->timestamps();

                $table->unique(['periodo_id', 'empleado_id'], 'uk_nom_det_per_emp');
            });
        }

        // ==================== FASE 6: POTENCIADORES OPERATIVOS, METAS, NOTIFICACIONES, TICKETS ====================
        if (!Schema::hasTable('credito_desembolso_medios')) {
            Schema::create('credito_desembolso_medios', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('credito_prendario_id');
                $table->enum('medio', ['EFECTIVO', 'CHEQUE', 'TRANSFERENCIA']);
                $table->decimal('monto', 14, 2);
                $table->unsignedBigInteger('cuenta_bancaria_id')->nullable();
                $table->string('referencia', 80)->nullable();
                $table->string('idempotency_key', 100)->nullable();
                $table->timestamps();

                $table->index('credito_prendario_id', 'idx_desem_med_cred');
            });
        }

        if (!Schema::hasTable('notificaciones_sistema')) {
            Schema::create('notificaciones_sistema', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('rol_destino', 40)->nullable();
                $table->unsignedBigInteger('sucursal_id')->nullable();
                $table->string('tipo', 50); // BOVEDA_PENDIENTE, TRANSFERENCIA, DESCUENTO, ANULACION, PLA_ALERTA
                $table->string('titulo', 160);
                $table->text('mensaje');
                $table->string('modulo', 60)->nullable();
                $table->unsignedBigInteger('referencia_id')->nullable();
                $table->boolean('leida')->default(false);
                $table->timestamp('leida_en')->nullable();
                $table->timestamps();

                $table->index(['leida', 'created_at'], 'idx_notif_leida_fec');
            });
        }

        if (!Schema::hasTable('metas_mensuales')) {
            Schema::create('metas_mensuales', function (Blueprint $table) {
                $table->id();
                $table->unsignedSmallInteger('anio');
                $table->unsignedTinyInteger('mes');
                $table->unsignedBigInteger('sucursal_id')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->decimal('meta_colocacion', 14, 2)->default(0.00);
                $table->decimal('meta_refrendos', 14, 2)->default(0.00);
                $table->decimal('meta_recuperacion', 14, 2)->default(0.00);
                $table->decimal('meta_ventas', 14, 2)->default(0.00);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('tickets_internos')) {
            Schema::create('tickets_internos', function (Blueprint $table) {
                $table->id();
                $table->string('codigo', 30)->unique();
                $table->unsignedBigInteger('sucursal_id')->nullable();
                $table->unsignedBigInteger('creado_por');
                $table->unsignedBigInteger('asignado_a')->nullable();
                $table->string('categoria', 60)->default('SOPORTE');
                $table->enum('prioridad', ['BAJA', 'MEDIA', 'ALTA', 'URGENTE'])->default('MEDIA');
                $table->enum('estado', ['ABIERTO', 'EN_PROCESO', 'RESUELTO', 'CERRADO'])->default('ABIERTO');
                $table->string('asunto', 180);
                $table->text('descripcion');
                $table->text('resolucion')->nullable();
                $table->timestamp('cerrado_en')->nullable();
                $table->timestamps();
            });
        }

        // ==================== FASE 7: CUMPLIMIENTO IVE / PLA AMPLIADO ====================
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

        if (!Schema::hasTable('cumplimiento_estados_patrimoniales')) {
            Schema::create('cumplimiento_estados_patrimoniales', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('empleado_id')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('nombre_completo', 180);
                $table->string('dpi', 30)->nullable();
                $table->string('puesto', 120)->nullable();
                $table->unsignedSmallInteger('anio');
                $table->decimal('activos_totales', 14, 2)->default(0.00);
                $table->decimal('pasivos_totales', 14, 2)->default(0.00);
                $table->decimal('patrimonio_neto', 14, 2)->default(0.00);
                $table->decimal('ingresos_anuales', 14, 2)->default(0.00);
                $table->text('observaciones')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('cumplimiento_rts')) {
            Schema::create('cumplimiento_rts', function (Blueprint $table) {
                $table->id();
                $table->string('numero_expediente', 40)->unique();
                $table->unsignedBigInteger('cliente_id')->nullable();
                $table->unsignedBigInteger('sucursal_id')->nullable();
                $table->date('fecha_deteccion');
                $table->decimal('monto_sospechoso', 14, 2)->default(0.00);
                $table->string('modalidad', 80)->nullable();
                $table->string('forma_pago', 60)->nullable();
                $table->text('descripcion_hechos');
                $table->text('analisis_oficial')->nullable();
                $table->enum('estado', ['EN_ANALISIS', 'REPORTADO_IVE', 'DESCARTADO'])->default('EN_ANALISIS');
                $table->unsignedBigInteger('oficial_id')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cumplimiento_rts');
        Schema::dropIfExists('cumplimiento_estados_patrimoniales');
        Schema::dropIfExists('tickets_internos');
        Schema::dropIfExists('metas_mensuales');
        Schema::dropIfExists('notificaciones_sistema');
        Schema::dropIfExists('credito_desembolso_medios');
        Schema::dropIfExists('nom_planilla_detalles');
        Schema::dropIfExists('nom_periodos');
        Schema::dropIfExists('nom_empleados');
        Schema::dropIfExists('nom_departamentos');
    }
};
