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

        // ==================== 1. EXPANSIÓN DE ENUMS A VARCHAR (MySQL/MariaDB + SQLite) ====================
        if (Schema::hasTable('nom_empleados') && Schema::hasColumn('nom_empleados', 'jornada')) {
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::statement("ALTER TABLE nom_empleados MODIFY COLUMN jornada VARCHAR(20) NOT NULL DEFAULT 'DIURNO'");
            } else {
                Schema::table('nom_empleados', function (Blueprint $table) {
                    $table->string('jornada', 20)->default('DIURNO')->change();
                });
            }
        }

        if (Schema::hasTable('nom_incidencias') && Schema::hasColumn('nom_incidencias', 'tipo')) {
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::statement('ALTER TABLE nom_incidencias MODIFY COLUMN tipo VARCHAR(40) NOT NULL');
            } else {
                Schema::table('nom_incidencias', function (Blueprint $table) {
                    $table->string('tipo', 40)->change();
                });
            }
        }

        // ==================== 2. COLUMNAS ADITIVAS EN TABLAS EXISTENTES ====================
        if (Schema::hasTable('nom_departamentos')) {
            Schema::table('nom_departamentos', function (Blueprint $table) {
                if (!Schema::hasColumn('nom_departamentos', 'sucursal_id')) {
                    $table->unsignedBigInteger('sucursal_id')->nullable();
                }
                if (!Schema::hasColumn('nom_departamentos', 'descripcion')) {
                    $table->string('descripcion', 255)->nullable();
                }
            });
        }

        if (Schema::hasTable('nom_frecuencias_pago')) {
            Schema::table('nom_frecuencias_pago', function (Blueprint $table) {
                if (!Schema::hasColumn('nom_frecuencias_pago', 'tipo')) {
                    $table->string('tipo', 20)->default('MENSUAL');
                }
                if (!Schema::hasColumn('nom_frecuencias_pago', 'pagos_mes')) {
                    $table->decimal('pagos_mes', 6, 2)->default(1.00);
                }
            });

            DB::table('nom_frecuencias_pago')->where('codigo', 'MENSUAL')->update(['tipo' => 'MENSUAL', 'pagos_mes' => 1.00]);
            DB::table('nom_frecuencias_pago')->where('codigo', 'QUINCENAL')->update(['tipo' => 'QUINCENAL', 'pagos_mes' => 2.00]);
            DB::table('nom_frecuencias_pago')->where('codigo', 'SEMANAL')->update(['tipo' => 'SEMANAL', 'pagos_mes' => 4.33]);

            if (!DB::table('nom_frecuencias_pago')->where('codigo', 'CATORCENAL')->exists()) {
                DB::table('nom_frecuencias_pago')->insert([
                    'codigo' => 'CATORCENAL',
                    'nombre' => 'Catorcenal (cada 14 días)',
                    'dias_periodo' => 14,
                    'tipo' => 'CATORCENAL',
                    'pagos_mes' => 2.17,
                    'porcentaje_anticipo_default' => 0.00,
                    'activo' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        if (Schema::hasTable('nom_empleados')) {
            Schema::table('nom_empleados', function (Blueprint $table) {
                if (!Schema::hasColumn('nom_empleados', 'cliente_id')) {
                    $table->unsignedBigInteger('cliente_id')->nullable();
                }
                if (!Schema::hasColumn('nom_empleados', 'genero')) {
                    $table->string('genero', 20)->nullable();
                }
                if (!Schema::hasColumn('nom_empleados', 'estado')) {
                    $table->string('estado', 20)->default('ACTIVO');
                }
                if (!Schema::hasColumn('nom_empleados', 'dias_vacaciones_contrato')) {
                    $table->unsignedSmallInteger('dias_vacaciones_contrato')->default(15);
                }
                if (!Schema::hasColumn('nom_empleados', 'cuenta_ahorro')) {
                    $table->string('cuenta_ahorro', 60)->nullable();
                }
                if (!Schema::hasColumn('nom_empleados', 'tiene_igss')) {
                    $table->boolean('tiene_igss')->default(true);
                }
                if (!Schema::hasColumn('nom_empleados', 'tiene_irtra')) {
                    $table->boolean('tiene_irtra')->default(true);
                }
                if (!Schema::hasColumn('nom_empleados', 'tiene_intecap')) {
                    $table->boolean('tiene_intecap')->default(true);
                }
                if (!Schema::hasColumn('nom_empleados', 'tiene_aguinaldo')) {
                    $table->boolean('tiene_aguinaldo')->default(true);
                }
                if (!Schema::hasColumn('nom_empleados', 'tiene_bono14')) {
                    $table->boolean('tiene_bono14')->default(true);
                }
                if (!Schema::hasColumn('nom_empleados', 'tiene_vacaciones')) {
                    $table->boolean('tiene_vacaciones')->default(true);
                }
                if (!Schema::hasColumn('nom_empleados', 'contratacion_actual_id')) {
                    $table->unsignedBigInteger('contratacion_actual_id')->nullable();
                }
            });

            DB::table('nom_empleados')->where('activo', false)->update(['estado' => 'INACTIVO']);
        }

        if (Schema::hasTable('nom_incidencias')) {
            Schema::table('nom_incidencias', function (Blueprint $table) {
                if (!Schema::hasColumn('nom_incidencias', 'fecha')) {
                    $table->date('fecha')->nullable();
                }
                if (!Schema::hasColumn('nom_incidencias', 'dias')) {
                    $table->decimal('dias', 8, 2)->default(0.00);
                }
                if (!Schema::hasColumn('nom_incidencias', 'con_goce')) {
                    $table->boolean('con_goce')->default(false);
                }
            });
        }

        if (Schema::hasTable('nom_descuentos_recurrentes')) {
            Schema::table('nom_descuentos_recurrentes', function (Blueprint $table) {
                if (!Schema::hasColumn('nom_descuentos_recurrentes', 'tipo_descuento')) {
                    $table->string('tipo_descuento', 25)->default('OTRO');
                }
                if (!Schema::hasColumn('nom_descuentos_recurrentes', 'monto_total')) {
                    $table->decimal('monto_total', 14, 2)->nullable();
                }
                if (!Schema::hasColumn('nom_descuentos_recurrentes', 'saldo_pendiente')) {
                    $table->decimal('saldo_pendiente', 14, 2)->nullable();
                }
                if (!Schema::hasColumn('nom_descuentos_recurrentes', 'prioridad')) {
                    $table->unsignedTinyInteger('prioridad')->default(5);
                }
                if (!Schema::hasColumn('nom_descuentos_recurrentes', 'observaciones')) {
                    $table->string('observaciones', 255)->nullable();
                }
            });
        }

        if (Schema::hasTable('nom_planilla_iva')) {
            Schema::table('nom_planilla_iva', function (Blueprint $table) {
                if (!Schema::hasColumn('nom_planilla_iva', 'tope_aplicado')) {
                    $table->decimal('tope_aplicado', 14, 2)->default(12000.00);
                }
                if (!Schema::hasColumn('nom_planilla_iva', 'encolar_ajuste_isr')) {
                    $table->boolean('encolar_ajuste_isr')->default(false);
                }
                if (!Schema::hasColumn('nom_planilla_iva', 'ajuste_aplicado_en')) {
                    $table->timestamp('ajuste_aplicado_en')->nullable();
                }
            });
        }

        if (Schema::hasTable('nom_param_contable_vigencias')) {
            Schema::table('nom_param_contable_vigencias', function (Blueprint $table) {
                if (!Schema::hasColumn('nom_param_contable_vigencias', 'porcentaje_anticipo_global')) {
                    $table->decimal('porcentaje_anticipo_global', 6, 2)->default(40.00);
                }
                if (!Schema::hasColumn('nom_param_contable_vigencias', 'cta_deposito_anticipo_id')) {
                    $table->unsignedBigInteger('cta_deposito_anticipo_id')->nullable();
                }
                if (!Schema::hasColumn('nom_param_contable_vigencias', 'cta_gasto_comisiones_id')) {
                    $table->unsignedBigInteger('cta_gasto_comisiones_id')->nullable();
                }
                if (!Schema::hasColumn('nom_param_contable_vigencias', 'cta_pasivo_judiciales_id')) {
                    $table->unsignedBigInteger('cta_pasivo_judiciales_id')->nullable();
                }
                if (!Schema::hasColumn('nom_param_contable_vigencias', 'tasa_indemnizacion')) {
                    $table->decimal('tasa_indemnizacion', 6, 4)->default(9.7222);
                }
                if (!Schema::hasColumn('nom_param_contable_vigencias', 'base_indemnizacion_tipo')) {
                    $table->string('base_indemnizacion_tipo', 20)->default('CON_PRESTACIONES');
                }
                if (!Schema::hasColumn('nom_param_contable_vigencias', 'incluir_incentivo_isr')) {
                    $table->boolean('incluir_incentivo_isr')->default(true);
                }
                if (!Schema::hasColumn('nom_param_contable_vigencias', 'tasa_complemento_igss')) {
                    $table->decimal('tasa_complemento_igss', 6, 2)->default(15.50);
                }
            });
        }

        if (Schema::hasTable('nom_provisiones_mensuales')) {
            Schema::table('nom_provisiones_mensuales', function (Blueprint $table) {
                if (!Schema::hasColumn('nom_provisiones_mensuales', 'departamento_id')) {
                    $table->unsignedBigInteger('departamento_id')->nullable();
                }
                if (!Schema::hasColumn('nom_provisiones_mensuales', 'tasa_indemnizacion')) {
                    $table->decimal('tasa_indemnizacion', 6, 4)->default(9.7222);
                }
                if (!Schema::hasColumn('nom_provisiones_mensuales', 'poliza_id')) {
                    $table->unsignedBigInteger('poliza_id')->nullable();
                }
            });
        }

        if (Schema::hasTable('nom_prestaciones_pagos')) {
            Schema::table('nom_prestaciones_pagos', function (Blueprint $table) {
                if (!Schema::hasColumn('nom_prestaciones_pagos', 'saldo_pendiente')) {
                    $table->decimal('saldo_pendiente', 14, 2)->default(0.00);
                }
                if (!Schema::hasColumn('nom_prestaciones_pagos', 'override_manual')) {
                    $table->boolean('override_manual')->default(false);
                }
                if (!Schema::hasColumn('nom_prestaciones_pagos', 'motivo_override')) {
                    $table->string('motivo_override', 255)->nullable();
                }
                if (!Schema::hasColumn('nom_prestaciones_pagos', 'salario_pendiente')) {
                    $table->decimal('salario_pendiente', 14, 2)->default(0.00);
                }
                if (!Schema::hasColumn('nom_prestaciones_pagos', 'incentivo_proporcional')) {
                    $table->decimal('incentivo_proporcional', 14, 2)->default(0.00);
                }
                if (!Schema::hasColumn('nom_prestaciones_pagos', 'descuento_prestamos')) {
                    $table->decimal('descuento_prestamos', 14, 2)->default(0.00);
                }
                if (!Schema::hasColumn('nom_prestaciones_pagos', 'igss_finiquito')) {
                    $table->decimal('igss_finiquito', 14, 2)->default(0.00);
                }
                if (!Schema::hasColumn('nom_prestaciones_pagos', 'poliza_id')) {
                    $table->unsignedBigInteger('poliza_id')->nullable();
                }
                if (!Schema::hasColumn('nom_prestaciones_pagos', 'estado')) {
                    $table->string('estado', 20)->default('APLICADO');
                }
            });
        }

        if (Schema::hasTable('nom_periodos')) {
            Schema::table('nom_periodos', function (Blueprint $table) {
                if (!Schema::hasColumn('nom_periodos', 'frecuencia_pago_id')) {
                    $table->unsignedBigInteger('frecuencia_pago_id')->nullable();
                }
                if (!Schema::hasColumn('nom_periodos', 'sucursal_id')) {
                    $table->unsignedBigInteger('sucursal_id')->nullable();
                }
                if (!Schema::hasColumn('nom_periodos', 'provisiones_registradas')) {
                    $table->boolean('provisiones_registradas')->default(false);
                }
            });
        }

        // ==================== 3. 18 TABLAS NUEVAS ====================
        if (!Schema::hasTable('nom_igss_parametros')) {
            Schema::create('nom_igss_parametros', function (Blueprint $table) {
                $table->id();
                $table->date('vigente_desde');
                $table->string('regimen', 25)->default('GENERAL');
                $table->decimal('tasa_laboral', 6, 4)->default(4.8300);
                $table->decimal('tasa_patronal', 6, 4)->default(10.6700);
                $table->decimal('tasa_intecap', 6, 4)->default(1.0000);
                $table->decimal('tasa_irtra', 6, 4)->default(1.0000);
                $table->decimal('tasa_complemento', 6, 4)->default(15.5000);
                $table->decimal('base_minima', 14, 2)->default(0.00);
                $table->boolean('activo')->default(true);
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
                $table->unique(['vigente_desde', 'regimen'], 'uk_nom_igss_param_vig_reg');
            });
        }

        if (!Schema::hasTable('nom_igss_regimen_depto')) {
            Schema::create('nom_igss_regimen_depto', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('departamento_id');
                $table->date('vigente_desde');
                $table->string('regimen', 25)->default('GENERAL');
                $table->boolean('activo')->default(true);
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
                $table->unique(['departamento_id', 'vigente_desde'], 'uk_nom_igss_reg_dep_vig');
            });
        }

        if (!Schema::hasTable('nom_igss_complemento_cuenta')) {
            Schema::create('nom_igss_complemento_cuenta', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('departamento_id');
                $table->date('vigente_desde');
                $table->unsignedBigInteger('cuenta_gasto_id');
                $table->boolean('activo')->default(true);
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
                $table->unique(['departamento_id', 'vigente_desde'], 'uk_nom_igss_comp_dep_vig');
            });
        }

        if (!Schema::hasTable('nom_isr_parametros')) {
            Schema::create('nom_isr_parametros', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('departamento_id')->default(0);
                $table->date('vigente_desde');
                $table->decimal('tasa_primer_tramo', 6, 4)->default(5.0000);
                $table->decimal('tasa_segundo_tramo', 6, 4)->default(7.0000);
                $table->decimal('deduccion_personal', 14, 2)->default(48000.00);
                $table->decimal('limite_primer_tramo', 14, 2)->default(300000.00);
                $table->decimal('tope_planilla_iva', 14, 2)->default(12000.00);
                $table->boolean('activo')->default(true);
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
                $table->unique(['departamento_id', 'vigente_desde'], 'uk_nom_isr_dep_vig');
            });
        }

        if (!Schema::hasTable('nom_actividades_costo')) {
            Schema::create('nom_actividades_costo', function (Blueprint $table) {
                $table->id();
                $table->string('codigo', 30)->unique();
                $table->string('nombre', 120);
                $table->string('descripcion', 255)->nullable();
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('nom_reparto_contable')) {
            Schema::create('nom_reparto_contable', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('departamento_id');
                $table->unsignedBigInteger('actividad_costo_id');
                $table->string('concepto', 40);
                $table->unsignedBigInteger('cuenta_contable_id');
                $table->decimal('porcentaje', 9, 4)->default(0.0000);
                $table->date('vigente_desde');
                $table->date('vigente_hasta')->nullable();
                $table->boolean('activo')->default(true);
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
                $table->index(['departamento_id', 'concepto', 'vigente_desde'], 'idx_nom_rep_dep_con_vig');
            });
        }

        if (!Schema::hasTable('nom_pagos')) {
            Schema::create('nom_pagos', function (Blueprint $table) {
                $table->id();
                $table->string('correlativo', 40)->unique();
                $table->unsignedBigInteger('periodo_id')->nullable();
                $table->unsignedBigInteger('empleado_id');
                $table->unsignedBigInteger('departamento_id')->nullable();
                $table->unsignedBigInteger('sucursal_id')->nullable();
                $table->string('tipo_pago', 30);
                $table->unsignedSmallInteger('anio');
                $table->unsignedTinyInteger('mes');
                $table->date('fecha_pago');
                $table->date('fecha_inicio')->nullable();
                $table->date('fecha_fin')->nullable();
                $table->decimal('dias_laborados', 8, 2)->default(30.00);
                $table->decimal('salario_ordinario', 14, 2)->default(0.00);
                $table->decimal('horas_extra_monto', 14, 2)->default(0.00);
                $table->decimal('bonificacion_incentivo', 14, 2)->default(0.00);
                $table->decimal('comisiones', 14, 2)->default(0.00);
                $table->decimal('otros_ingresos', 14, 2)->default(0.00);
                $table->decimal('total_devengado', 14, 2)->default(0.00);
                $table->decimal('igss_laboral', 14, 2)->default(0.00);
                $table->decimal('isr_retenido', 14, 2)->default(0.00);
                $table->decimal('embargos_judiciales', 14, 2)->default(0.00);
                $table->decimal('anticipo_descontado', 14, 2)->default(0.00);
                $table->decimal('prestamos_descontados', 14, 2)->default(0.00);
                $table->decimal('otros_descuentos', 14, 2)->default(0.00);
                $table->decimal('total_deducciones', 14, 2)->default(0.00);
                $table->decimal('salario_neto', 14, 2)->default(0.00);
                $table->decimal('igss_patronal', 14, 2)->default(0.00);
                $table->decimal('irtra', 14, 2)->default(0.00);
                $table->decimal('intecap', 14, 2)->default(0.00);
                $table->decimal('complemento_igss', 14, 2)->default(0.00);
                $table->string('estado', 25)->default('PREVISUALIZADO');
                $table->unsignedBigInteger('poliza_id')->nullable();
                $table->boolean('override_manual')->default(false);
                $table->string('motivo_override', 255)->nullable();
                $table->longText('detalle_calculo')->nullable();
                $table->string('observaciones', 255)->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->unsignedBigInteger('aplicado_por')->nullable();
                $table->timestamp('aplicado_en')->nullable();
                $table->unsignedBigInteger('anulado_por')->nullable();
                $table->timestamp('anulado_en')->nullable();
                $table->string('motivo_anulacion', 255)->nullable();
                $table->timestamps();
                $table->index(['empleado_id', 'tipo_pago', 'anio', 'mes'], 'idx_nom_pagos_emp_tip_per');
            });
        }

        if (!Schema::hasTable('nom_pago_descuentos')) {
            Schema::create('nom_pago_descuentos', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('pago_id');
                $table->string('tipo', 30);
                $table->unsignedBigInteger('referencia_id')->nullable();
                $table->string('concepto', 160);
                $table->decimal('monto_solicitado', 14, 2)->default(0.00);
                $table->decimal('monto_aplicado', 14, 2)->default(0.00);
                $table->unsignedTinyInteger('prioridad')->default(5);
                $table->timestamps();
                $table->index('pago_id', 'idx_nom_pago_desc_pago');
            });
        }

        if (!Schema::hasTable('nom_vacaciones')) {
            Schema::create('nom_vacaciones', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('empleado_id');
                $table->unsignedBigInteger('contrato_id')->nullable();
                $table->date('ciclo_inicio');
                $table->date('ciclo_fin');
                $table->string('modalidad', 20)->default('GOZADAS');
                $table->date('fecha_inicio')->nullable();
                $table->date('fecha_fin')->nullable();
                $table->decimal('dias_derecho', 8, 2)->default(15.00);
                $table->decimal('dias_solicitados', 8, 2)->default(0.00);
                $table->decimal('monto_pagado', 14, 2)->default(0.00);
                $table->string('estado', 25)->default('PROGRAMADA');
                $table->unsignedBigInteger('pago_id')->nullable();
                $table->string('observaciones', 255)->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
                $table->index(['empleado_id', 'ciclo_inicio'], 'idx_nom_vac_emp_ciclo');
            });
        }

        if (!Schema::hasTable('nom_polizas')) {
            Schema::create('nom_polizas', function (Blueprint $table) {
                $table->id();
                $table->string('codigo', 50)->unique();
                $table->unsignedBigInteger('periodo_id')->nullable();
                $table->unsignedSmallInteger('anio');
                $table->unsignedTinyInteger('mes');
                $table->string('tipo_poliza_nomina', 30);
                $table->string('subtipo_prestacion', 30)->nullable();
                $table->unsignedBigInteger('departamento_id')->nullable();
                $table->unsignedBigInteger('sucursal_id')->nullable();
                $table->date('fecha_poliza');
                $table->string('glosa', 255);
                $table->decimal('total_debe', 14, 2)->default(0.00);
                $table->decimal('total_haber', 14, 2)->default(0.00);
                $table->string('estado', 25)->default('BORRADOR');
                $table->unsignedBigInteger('diario_id')->nullable();
                $table->unsignedBigInteger('diario_reverso_id')->nullable();
                $table->longText('detalle_json')->nullable();
                $table->longText('resumen_igss_json')->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->unsignedBigInteger('contabilizado_por')->nullable();
                $table->timestamp('contabilizado_en')->nullable();
                $table->unsignedBigInteger('anulado_por')->nullable();
                $table->timestamp('anulado_en')->nullable();
                $table->string('motivo_anulacion', 255)->nullable();
                $table->timestamps();
                $table->index(['anio', 'mes', 'tipo_poliza_nomina'], 'idx_nom_pol_per_tipo');
            });
        }

        if (!Schema::hasTable('nom_planilla_grupos')) {
            Schema::create('nom_planilla_grupos', function (Blueprint $table) {
                $table->id();
                $table->string('tipo_planilla', 30)->default('SUELDOS');
                $table->string('nombre', 120);
                $table->text('departamentos_json')->nullable();
                $table->unsignedSmallInteger('orden')->default(1);
                $table->string('elaboro_nombre', 120)->nullable();
                $table->string('elaboro_cargo', 120)->nullable();
                $table->string('reviso_nombre', 120)->nullable();
                $table->string('reviso_cargo', 120)->nullable();
                $table->string('vobo_nombre', 120)->nullable();
                $table->string('vobo_cargo', 120)->nullable();
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('nom_contratos')) {
            Schema::create('nom_contratos', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('empleado_id');
                $table->unsignedSmallInteger('numero_ciclo')->default(1);
                $table->date('fecha_ingreso');
                $table->date('fecha_baja')->nullable();
                $table->string('motivo_baja', 255)->nullable();
                $table->decimal('salario_inicial', 14, 2)->default(0.00);
                $table->string('puesto', 120)->nullable();
                $table->string('estado', 25)->default('VIGENTE');
                $table->unsignedBigInteger('finiquito_id')->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
                $table->index(['empleado_id', 'estado'], 'idx_nom_contratos_emp_est');
            });
        }

        if (!Schema::hasTable('nom_patrono_igss')) {
            Schema::create('nom_patrono_igss', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sucursal_id')->nullable();
                $table->string('numero_patronal', 60);
                $table->string('razon_social', 180);
                $table->string('nit_patrono', 30)->nullable();
                $table->string('codigo_centro_trabajo', 40)->nullable();
                $table->string('direccion', 255)->nullable();
                $table->boolean('activo')->default(true);
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('nom_conceptos_ingreso')) {
            Schema::create('nom_conceptos_ingreso', function (Blueprint $table) {
                $table->id();
                $table->string('codigo', 30)->unique();
                $table->string('nombre', 120);
                $table->boolean('afecto_igss')->default(true);
                $table->boolean('afecto_isr')->default(true);
                $table->boolean('es_comision')->default(false);
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('nom_ingresos_variables')) {
            Schema::create('nom_ingresos_variables', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('empleado_id');
                $table->unsignedBigInteger('concepto_ingreso_id');
                $table->unsignedSmallInteger('anio');
                $table->unsignedTinyInteger('mes');
                $table->date('fecha')->nullable();
                $table->decimal('monto', 14, 2)->default(0.00);
                $table->string('observaciones', 255)->nullable();
                $table->string('estado', 25)->default('ACTIVO');
                $table->unsignedBigInteger('pago_id')->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
                $table->index(['anio', 'mes', 'empleado_id'], 'idx_nom_ing_var_per_emp');
            });
        }

        if (!Schema::hasTable('nom_excepciones')) {
            Schema::create('nom_excepciones', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('empleado_id');
                $table->unsignedSmallInteger('anio')->nullable();
                $table->unsignedTinyInteger('mes')->nullable();
                $table->string('tipo', 40);
                $table->string('valor_texto', 160)->nullable();
                $table->decimal('valor_numerico', 14, 4)->nullable();
                $table->string('motivo', 255)->nullable();
                $table->boolean('activo')->default(true);
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
                $table->index(['empleado_id', 'activo'], 'idx_nom_exc_emp_act');
            });
        }

        if (!Schema::hasTable('nom_recibos_firmados')) {
            Schema::create('nom_recibos_firmados', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('pago_id')->nullable();
                $table->unsignedBigInteger('planilla_detalle_id')->nullable();
                $table->unsignedBigInteger('empleado_id');
                $table->unsignedSmallInteger('anio');
                $table->unsignedTinyInteger('mes');
                $table->string('archivo_path', 255);
                $table->string('archivo_nombre', 180);
                $table->string('mime_type', 100)->nullable();
                $table->unsignedBigInteger('tamano_bytes')->default(0);
                $table->string('observaciones', 255)->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
                $table->index(['empleado_id', 'anio', 'mes'], 'idx_nom_rec_firm_emp_per');
            });
        }

        if (!Schema::hasTable('nom_calendario_pagos')) {
            Schema::create('nom_calendario_pagos', function (Blueprint $table) {
                $table->id();
                $table->unsignedSmallInteger('anio');
                $table->unsignedTinyInteger('mes');
                $table->unsignedBigInteger('frecuencia_pago_id')->nullable();
                $table->string('tipo_pago', 30);
                $table->date('fecha_programada');
                $table->date('fecha_corte')->nullable();
                $table->string('estado', 25)->default('PROGRAMADO');
                $table->unsignedBigInteger('periodo_id')->nullable();
                $table->string('observaciones', 255)->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
                $table->index(['anio', 'mes', 'tipo_pago'], 'idx_nom_cal_per_tipo');
            });
        }
    }

    public function down(): void
    {
        foreach ([
            'nom_calendario_pagos',
            'nom_recibos_firmados',
            'nom_excepciones',
            'nom_ingresos_variables',
            'nom_conceptos_ingreso',
            'nom_patrono_igss',
            'nom_contratos',
            'nom_planilla_grupos',
            'nom_polizas',
            'nom_vacaciones',
            'nom_pago_descuentos',
            'nom_pagos',
            'nom_reparto_contable',
            'nom_actividades_costo',
            'nom_isr_parametros',
            'nom_igss_complemento_cuenta',
            'nom_igss_regimen_depto',
            'nom_igss_parametros',
        ] as $tabla) {
            Schema::dropIfExists($tabla);
        }
    }
};
