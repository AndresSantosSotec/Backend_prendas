<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Flags opt-in del Motor Universal de Créditos (todos nacen en false).
     */
    private const CONFIG_FLAGS = [
        [
            'clave' => 'creditos_motor_universal_habilitado',
            'valor' => 'false',
            'tipo' => 'boolean',
            'grupo' => 'creditos_motor',
            'descripcion' => 'Habilita la configuración del Motor Universal de Créditos (universal_v1) en planes de interés.',
            'editable_por_usuario' => true,
        ],
        [
            'clave' => 'creditos_iva_intereses_mora',
            'valor' => 'false',
            'tipo' => 'boolean',
            'grupo' => 'creditos_motor',
            'descripcion' => 'Habilita el desglose informativo de IVA (1.12) sobre intereses y mora en reestructuración.',
            'editable_por_usuario' => true,
        ],
        [
            'clave' => 'creditos_validar_antisobrepago_estricto',
            'valor' => 'false',
            'tipo' => 'boolean',
            'grupo' => 'creditos_motor',
            'descripcion' => 'Activa validación estricta anti-sobrepago por concepto (capital/interés) en créditos universales.',
            'editable_por_usuario' => true,
        ],
        [
            'clave' => 'creditos_calendario_feriados_activo',
            'valor' => 'false',
            'tipo' => 'boolean',
            'grupo' => 'creditos_motor',
            'descripcion' => 'Activa la aplicación de calendario laboral y feriados para planes que lo soliciten.',
            'editable_por_usuario' => true,
        ],
    ];

    public function up(): void
    {
        if (!Schema::hasTable('calendario_laboral')) {
            Schema::create('calendario_laboral', function (Blueprint $table) {
                $table->id();
                $table->foreignId('sucursal_id')->nullable()->constrained('sucursales')->nullOnDelete();
                $table->unsignedTinyInteger('dia_semana')->comment('1=Lunes .. 7=Domingo');
                $table->boolean('es_laboral')->default(true);
                $table->boolean('cuenta_para_mora')->default(true);
                $table->unsignedTinyInteger('dia_ajuste')->nullable()->comment('1=Lunes .. 7=Domingo');
                $table->timestamps();

                $table->unique(['sucursal_id', 'dia_semana'], 'uk_cal_lab_suc_dia');
            });
        }

        if (!Schema::hasTable('feriados')) {
            Schema::create('feriados', function (Blueprint $table) {
                $table->id();
                $table->foreignId('sucursal_id')->nullable()->constrained('sucursales')->nullOnDelete();
                $table->date('fecha');
                $table->string('descripcion', 150);
                $table->boolean('recurrente_anual')->default(false);
                $table->boolean('activo')->default(true);
                $table->timestamps();

                $table->index(['fecha', 'activo'], 'idx_feriados_fecha_activo');
                $table->index(['sucursal_id', 'fecha'], 'idx_feriados_suc_fecha');
            });
        }

        if (!Schema::hasTable('credito_atributos')) {
            Schema::create('credito_atributos', function (Blueprint $table) {
                $table->id();
                $table->foreignId('credito_id')->constrained('creditos_prendarios')->cascadeOnDelete();
                $table->string('clave', 60);
                $table->text('valor')->nullable();
                $table->timestamp('updated_at')->nullable();

                $table->unique(['credito_id', 'clave'], 'uk_cred_atrib_clave');
            });
        }

        if (!Schema::hasTable('bitacora_plan_pagos')) {
            Schema::create('bitacora_plan_pagos', function (Blueprint $table) {
                $table->id();
                $table->foreignId('credito_id')->constrained('creditos_prendarios')->cascadeOnDelete();
                $table->string('evento', 60);
                $table->unsignedBigInteger('pago_id')->nullable();
                $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
                $table->text('motivo')->nullable();
                $table->json('snapshot_cuotas_json');
                $table->timestamp('created_at')->nullable();

                $table->index(['credito_id', 'created_at'], 'idx_bit_plan_cred_fecha');
            });
        }

        if (!Schema::hasTable('mora_condonacion_logs')) {
            Schema::create('mora_condonacion_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('credito_id')->constrained('creditos_prendarios')->cascadeOnDelete();
                $table->unsignedBigInteger('pago_id')->nullable();
                $table->unsignedInteger('nro_cuota')->nullable();
                $table->decimal('mora_original', 14, 2);
                $table->decimal('mora_cobrada', 14, 2);
                $table->string('tipo_autorizacion', 40);
                $table->foreignId('autorizado_por')->nullable()->constrained('users')->nullOnDelete();
                $table->text('motivo')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['credito_id', 'created_at'], 'idx_mora_cond_cred_fecha');
            });
        }

        if (Schema::hasTable('creditos_prendarios') && !Schema::hasColumn('creditos_prendarios', 'reglas_calculo_json')) {
            Schema::table('creditos_prendarios', function (Blueprint $table) {
                $table->json('reglas_calculo_json')->nullable()->after('permite_refrendo');
            });
        }

        if (Schema::hasTable('planes_interes_categoria') && !Schema::hasColumn('planes_interes_categoria', 'reglas_motor_json')) {
            Schema::table('planes_interes_categoria', function (Blueprint $table) {
                $table->json('reglas_motor_json')->nullable()->after('orden');
            });
        }

        if (Schema::hasTable('credito_plan_pagos') && !Schema::hasColumn('credito_plan_pagos', 'puntualidad')) {
            Schema::table('credito_plan_pagos', function (Blueprint $table) {
                $table->unsignedTinyInteger('puntualidad')
                    ->nullable()
                    ->after('estado')
                    ->comment('1=Puntual, 0=Impuntual, 2=Pendiente no vencida');
            });
        }

        if (Schema::hasTable('configuraciones_sistema')) {
            $now = now();
            foreach (self::CONFIG_FLAGS as $flag) {
                $exists = DB::table('configuraciones_sistema')->where('clave', $flag['clave'])->exists();
                if (!$exists) {
                    DB::table('configuraciones_sistema')->insert(array_merge($flag, [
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
                ->whereIn('clave', array_column(self::CONFIG_FLAGS, 'clave'))
                ->delete();
        }

        if (Schema::hasTable('credito_plan_pagos') && Schema::hasColumn('credito_plan_pagos', 'puntualidad')) {
            Schema::table('credito_plan_pagos', function (Blueprint $table) {
                $table->dropColumn('puntualidad');
            });
        }

        if (Schema::hasTable('planes_interes_categoria') && Schema::hasColumn('planes_interes_categoria', 'reglas_motor_json')) {
            Schema::table('planes_interes_categoria', function (Blueprint $table) {
                $table->dropColumn('reglas_motor_json');
            });
        }

        if (Schema::hasTable('creditos_prendarios') && Schema::hasColumn('creditos_prendarios', 'reglas_calculo_json')) {
            Schema::table('creditos_prendarios', function (Blueprint $table) {
                $table->dropColumn('reglas_calculo_json');
            });
        }

        Schema::dropIfExists('mora_condonacion_logs');
        Schema::dropIfExists('bitacora_plan_pagos');
        Schema::dropIfExists('credito_atributos');
        Schema::dropIfExists('feriados');
        Schema::dropIfExists('calendario_laboral');
    }
};
