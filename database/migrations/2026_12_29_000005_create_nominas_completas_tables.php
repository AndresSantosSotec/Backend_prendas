<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('nom_frecuencias_pago')) {
            Schema::create('nom_frecuencias_pago', function (Blueprint $table) {
                $table->id();
                $table->string('codigo', 30)->unique();
                $table->string('nombre', 100);
                $table->unsignedSmallInteger('dias_periodo')->default(30);
                $table->decimal('porcentaje_anticipo_default', 5, 2)->default(40.00);
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        if (Schema::hasTable('nom_frecuencias_pago') && DB::table('nom_frecuencias_pago')->count() === 0) {
            $now = now();
            foreach ([
                ['codigo' => 'MENSUAL', 'nombre' => 'Mensual (con anticipo opcional)', 'dias_periodo' => 30, 'porcentaje_anticipo_default' => 40.00],
                ['codigo' => 'QUINCENAL', 'nombre' => 'Quincenal (1ra quincena + fin de mes)', 'dias_periodo' => 15, 'porcentaje_anticipo_default' => 50.00],
                ['codigo' => 'SEMANAL', 'nombre' => 'Semanal', 'dias_periodo' => 7, 'porcentaje_anticipo_default' => 0.00],
            ] as $f) {
                DB::table('nom_frecuencias_pago')->insert(array_merge($f, ['activo' => true, 'created_at' => $now, 'updated_at' => $now]));
            }
        }

        if (Schema::hasTable('nom_departamentos') && DB::table('nom_departamentos')->count() === 0) {
            $now = now();
            foreach ([
                ['codigo' => 'ADM', 'nombre' => 'Administración y Gerencia'],
                ['codigo' => 'OPE', 'nombre' => 'Operaciones y Caja'],
                ['codigo' => 'VAL', 'nombre' => 'Valuación y Empeños'],
                ['codigo' => 'SEG', 'nombre' => 'Seguridad'],
                ['codigo' => 'VEN', 'nombre' => 'Ventas de Vitrina'],
            ] as $d) {
                DB::table('nom_departamentos')->insert(array_merge($d, ['activo' => true, 'created_at' => $now, 'updated_at' => $now]));
            }
        }

        if (!Schema::hasTable('nom_historial_salarios')) {
            Schema::create('nom_historial_salarios', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('empleado_id');
                $table->decimal('salario_anterior', 14, 2)->default(0.00);
                $table->decimal('salario_nuevo', 14, 2);
                $table->decimal('bonificacion_anterior', 14, 2)->default(0.00);
                $table->decimal('bonificacion_nueva', 14, 2)->default(250.00);
                $table->date('fecha_vigencia');
                $table->string('motivo', 255)->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
                $table->index('empleado_id', 'idx_nom_hist_emp');
            });
        }

        if (!Schema::hasTable('nom_incidencias')) {
            Schema::create('nom_incidencias', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('empleado_id');
                $table->unsignedSmallInteger('anio');
                $table->unsignedTinyInteger('mes');
                $table->enum('tipo', ['SUSPENSION_IGSS', 'MATERNIDAD', 'FALTA', 'HORAS_EXTRA', 'VACACIONES', 'BONO_VARIABLE']);
                $table->date('fecha_inicio')->nullable();
                $table->date('fecha_fin')->nullable();
                $table->decimal('cantidad', 10, 2)->default(0.00);
                $table->decimal('monto', 14, 2)->default(0.00);
                $table->string('observaciones', 255)->nullable();
                $table->enum('estado', ['ACTIVA', 'APLICADA', 'ANULADA'])->default('ACTIVA');
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
                $table->index(['anio', 'mes', 'empleado_id'], 'idx_nom_inc_per_emp');
            });
        }

        if (!Schema::hasTable('nom_descuentos_recurrentes')) {
            Schema::create('nom_descuentos_recurrentes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('empleado_id');
                $table->string('concepto', 160);
                $table->decimal('monto_mensual', 14, 2);
                $table->date('fecha_inicio');
                $table->date('fecha_fin')->nullable();
                $table->boolean('activo')->default(true);
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('nom_prestamos_internos')) {
            Schema::create('nom_prestamos_internos', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('empleado_id');
                $table->date('fecha_otorgamiento');
                $table->decimal('monto_total', 14, 2);
                $table->decimal('cuota_mensual', 14, 2);
                $table->decimal('saldo_pendiente', 14, 2);
                $table->enum('estado', ['ACTIVO', 'LIQUIDADO', 'ANULADO'])->default('ACTIVO');
                $table->string('observaciones', 255)->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('nom_prestamo_abonos')) {
            Schema::create('nom_prestamo_abonos', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('prestamo_id');
                $table->unsignedBigInteger('periodo_id')->nullable();
                $table->date('fecha');
                $table->decimal('monto', 14, 2);
                $table->decimal('saldo_posterior', 14, 2);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('nom_planilla_iva')) {
            Schema::create('nom_planilla_iva', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('empleado_id');
                $table->unsignedSmallInteger('anio');
                $table->decimal('credito_iva_anual', 14, 2)->default(0.00);
                $table->string('observaciones', 255)->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
                $table->unique(['empleado_id', 'anio'], 'uk_nom_iva_emp_anio');
            });
        }

        if (!Schema::hasTable('nom_param_contable_vigencias')) {
            Schema::create('nom_param_contable_vigencias', function (Blueprint $table) {
                $table->id();
                $table->date('vigente_desde');
                $table->string('nombre', 120);
                $table->decimal('tasa_igss_laboral', 6, 2)->default(4.83);
                $table->decimal('tasa_igss_patronal', 6, 2)->default(10.67);
                $table->decimal('tasa_irtra', 6, 2)->default(1.00);
                $table->decimal('tasa_intecap', 6, 2)->default(1.00);
                $table->decimal('base_minima_igss', 14, 2)->default(0.00);
                $table->unsignedBigInteger('cta_anticipo_id')->nullable();
                $table->unsignedBigInteger('cta_sueldos_pagar_id')->nullable();
                $table->unsignedBigInteger('cta_banco_caja_id')->nullable();
                $table->unsignedBigInteger('cta_gasto_sueldos_id')->nullable();
                $table->unsignedBigInteger('cta_gasto_bonificacion_id')->nullable();
                $table->unsignedBigInteger('cta_gasto_horas_extra_id')->nullable();
                $table->unsignedBigInteger('cta_gasto_cuota_patronal_id')->nullable();
                $table->unsignedBigInteger('cta_gasto_aguinaldo_id')->nullable();
                $table->unsignedBigInteger('cta_gasto_bono14_id')->nullable();
                $table->unsignedBigInteger('cta_gasto_vacaciones_id')->nullable();
                $table->unsignedBigInteger('cta_gasto_indemnizacion_id')->nullable();
                $table->unsignedBigInteger('cta_gasto_complemento_igss_id')->nullable();
                $table->unsignedBigInteger('cta_pasivo_igss_id')->nullable();
                $table->unsignedBigInteger('cta_pasivo_isr_id')->nullable();
                $table->unsignedBigInteger('cta_pasivo_descuentos_id')->nullable();
                $table->unsignedBigInteger('cta_prov_aguinaldo_id')->nullable();
                $table->unsignedBigInteger('cta_prov_bono14_id')->nullable();
                $table->unsignedBigInteger('cta_prov_vacaciones_id')->nullable();
                $table->unsignedBigInteger('cta_prov_indemnizacion_id')->nullable();
                $table->boolean('activo')->default(true);
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('nom_param_reparto_depto')) {
            Schema::create('nom_param_reparto_depto', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('vigencia_id');
                $table->unsignedBigInteger('departamento_id');
                $table->string('actividad', 120)->nullable();
                $table->decimal('porcentaje', 6, 2)->default(0.00);
                $table->unsignedBigInteger('cta_gasto_override_id')->nullable();
                $table->unsignedBigInteger('cta_isr_override_id')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('nom_provisiones_mensuales')) {
            Schema::create('nom_provisiones_mensuales', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('periodo_id');
                $table->unsignedBigInteger('empleado_id');
                $table->unsignedSmallInteger('anio');
                $table->unsignedTinyInteger('mes');
                $table->decimal('sueldo_devengado_real', 14, 2)->default(0.00);
                $table->decimal('prov_aguinaldo', 14, 2)->default(0.00);
                $table->decimal('prov_bono14', 14, 2)->default(0.00);
                $table->decimal('prov_vacaciones', 14, 2)->default(0.00);
                $table->decimal('prov_indemnizacion', 14, 2)->default(0.00);
                $table->unsignedBigInteger('diario_id')->nullable();
                $table->timestamps();
                $table->unique(['anio', 'mes', 'empleado_id'], 'uk_nom_prov_per_emp');
            });
        }

        if (!Schema::hasTable('nom_prestaciones_pagos')) {
            Schema::create('nom_prestaciones_pagos', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('empleado_id');
                $table->unsignedBigInteger('periodo_id')->nullable();
                $table->enum('tipo', ['AGUINALDO', 'BONO14', 'VACACIONES', 'FINIQUITO']);
                $table->unsignedSmallInteger('anio');
                $table->date('fecha_pago');
                $table->string('modalidad', 20)->nullable();
                $table->integer('dias_calculados')->default(0);
                $table->decimal('salario_promedio', 14, 2)->default(0.00);
                $table->decimal('indemnizacion', 14, 2)->default(0.00);
                $table->decimal('aguinaldo', 14, 2)->default(0.00);
                $table->decimal('bono14', 14, 2)->default(0.00);
                $table->decimal('vacaciones', 14, 2)->default(0.00);
                $table->decimal('preaviso', 14, 2)->default(0.00);
                $table->decimal('monto_total', 14, 2)->default(0.00);
                $table->boolean('despido_injustificado')->default(false);
                $table->unsignedBigInteger('diario_id')->nullable();
                $table->string('observaciones', 255)->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
            });
        }

        // Extensiones idempotentes a tablas existentes
        if (Schema::hasTable('nom_empleados')) {
            Schema::table('nom_empleados', function (Blueprint $table) {
                foreach ([
                    'frecuencia_pago_id' => fn () => $table->unsignedBigInteger('frecuencia_pago_id')->nullable(),
                    'telefono' => fn () => $table->string('telefono', 40)->nullable(),
                    'email' => fn () => $table->string('email', 120)->nullable(),
                    'direccion' => fn () => $table->string('direccion', 255)->nullable(),
                    'fecha_nacimiento' => fn () => $table->date('fecha_nacimiento')->nullable(),
                    'motivo_baja' => fn () => $table->string('motivo_baja', 255)->nullable(),
                ] as $col => $adder) {
                    if (!Schema::hasColumn('nom_empleados', $col)) {
                        $adder();
                    }
                }
            });
        }

        if (Schema::hasTable('nom_periodos')) {
            Schema::table('nom_periodos', function (Blueprint $table) {
                foreach ([
                    'reabierto_por' => fn () => $table->unsignedBigInteger('reabierto_por')->nullable(),
                    'reabierto_en' => fn () => $table->timestamp('reabierto_en')->nullable(),
                    'motivo_reapertura' => fn () => $table->string('motivo_reapertura', 255)->nullable(),
                    'modalidad_aguinaldo' => fn () => $table->string('modalidad_aguinaldo', 20)->default('100'),
                    'diario_provision_id' => fn () => $table->unsignedBigInteger('diario_provision_id')->nullable(),
                    'firmantes_json' => fn () => $table->text('firmantes_json')->nullable(),
                ] as $col => $adder) {
                    if (!Schema::hasColumn('nom_periodos', $col)) {
                        $adder();
                    }
                }
            });
        }

        if (Schema::hasTable('nom_planilla_detalles')) {
            Schema::table('nom_planilla_detalles', function (Blueprint $table) {
                foreach ([
                    'dias_laborados' => fn () => $table->unsignedTinyInteger('dias_laborados')->default(30),
                    'dias_suspension' => fn () => $table->unsignedTinyInteger('dias_suspension')->default(0),
                    'base_isr_variable' => fn () => $table->decimal('base_isr_variable', 14, 2)->default(0.00),
                    'credito_iva' => fn () => $table->decimal('credito_iva', 14, 2)->default(0.00),
                    'es_anticipo' => fn () => $table->boolean('es_anticipo')->default(false),
                    'prestamo_descontado' => fn () => $table->decimal('prestamo_descontado', 14, 2)->default(0.00),
                ] as $col => $adder) {
                    if (!Schema::hasColumn('nom_planilla_detalles', $col)) {
                        $adder();
                    }
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('nom_prestaciones_pagos');
        Schema::dropIfExists('nom_provisiones_mensuales');
        Schema::dropIfExists('nom_param_reparto_depto');
        Schema::dropIfExists('nom_param_contable_vigencias');
        Schema::dropIfExists('nom_planilla_iva');
        Schema::dropIfExists('nom_prestamo_abonos');
        Schema::dropIfExists('nom_prestamos_internos');
        Schema::dropIfExists('nom_descuentos_recurrentes');
        Schema::dropIfExists('nom_incidencias');
        Schema::dropIfExists('nom_historial_salarios');
        Schema::dropIfExists('nom_frecuencias_pago');
    }
};
