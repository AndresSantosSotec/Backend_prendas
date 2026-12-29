<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Ampliar forma_desembolso en MySQL/MariaDB para soportar 'mixto' y 'deposito_bancario'
        if (Schema::hasTable('creditos_prendarios') && Schema::hasColumn('creditos_prendarios', 'forma_desembolso')) {
            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                DB::statement('ALTER TABLE creditos_prendarios MODIFY COLUMN forma_desembolso VARCHAR(30) NULL');
            }
        }

        // 2. Extender credito_desembolso_medios
        if (Schema::hasTable('credito_desembolso_medios')) {
            Schema::table('credito_desembolso_medios', function (Blueprint $table) {
                if (!Schema::hasColumn('credito_desembolso_medios', 'banco_movimiento_id')) {
                    $table->unsignedBigInteger('banco_movimiento_id')->nullable();
                }
                if (!Schema::hasColumn('credito_desembolso_medios', 'caja_movimiento_id')) {
                    $table->unsignedBigInteger('caja_movimiento_id')->nullable();
                }
                if (!Schema::hasColumn('credito_desembolso_medios', 'diario_id')) {
                    $table->unsignedBigInteger('diario_id')->nullable();
                }
                if (!Schema::hasColumn('credito_desembolso_medios', 'beneficiario')) {
                    $table->string('beneficiario', 180)->nullable();
                }
            });
        }

        // 3. Crear credito_reestructuraciones
        if (!Schema::hasTable('credito_reestructuraciones')) {
            Schema::create('credito_reestructuraciones', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('credito_prendario_id');
                $table->unsignedBigInteger('sucursal_id')->nullable();
                $table->date('fecha');
                $table->text('motivo');
                $table->longText('plan_anterior_json');
                $table->longText('plan_nuevo_json');
                $table->decimal('capital_reestructurado', 14, 2)->default(0.00);
                $table->decimal('tasa_interes_nueva', 8, 2)->default(0.00);
                $table->unsignedSmallInteger('numero_cuotas_nuevas')->default(1);
                $table->string('tipo_interes_nuevo', 30)->default('mensual');
                $table->date('fecha_primer_pago_nueva');
                $table->unsignedBigInteger('aprobado_por');
                $table->unsignedBigInteger('diario_id')->nullable();
                $table->timestamps();

                $table->index('credito_prendario_id', 'idx_reest_cred');
            });
        }

        // 4. Extender notificaciones_sistema
        if (Schema::hasTable('notificaciones_sistema')) {
            Schema::table('notificaciones_sistema', function (Blueprint $table) {
                if (!Schema::hasColumn('notificaciones_sistema', 'prioridad')) {
                    $table->string('prioridad', 20)->default('normal');
                }
                if (!Schema::hasColumn('notificaciones_sistema', 'url_modulo')) {
                    $table->string('url_modulo', 80)->nullable();
                }
                if (!Schema::hasColumn('notificaciones_sistema', 'datos_extra')) {
                    $table->text('datos_extra')->nullable();
                }
            });
        }

        // 5. Extender metas_mensuales
        if (Schema::hasTable('metas_mensuales')) {
            Schema::table('metas_mensuales', function (Blueprint $table) {
                if (!Schema::hasColumn('metas_mensuales', 'notas')) {
                    $table->text('notas')->nullable();
                }
                if (!Schema::hasColumn('metas_mensuales', 'creado_por')) {
                    $table->unsignedBigInteger('creado_por')->nullable();
                }
            });
        }

        // 6. Crear ticket_comentarios
        if (!Schema::hasTable('ticket_comentarios')) {
            Schema::create('ticket_comentarios', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('ticket_id');
                $table->unsignedBigInteger('user_id');
                $table->text('mensaje');
                $table->string('adjunto_path', 255)->nullable();
                $table->boolean('es_interno')->default(false);
                $table->timestamps();

                $table->index('ticket_id', 'idx_tkt_com_ticket');
            });
        }

        // 7. Crear cliente_biometrias
        if (!Schema::hasTable('cliente_biometrias')) {
            Schema::create('cliente_biometrias', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('cliente_id');
                $table->string('dedo', 40)->default('indice_derecho');
                $table->string('template_hash', 128);
                $table->text('template_cifrado')->nullable();
                $table->string('algoritmo', 40)->default('SHA256_TEMPLATE');
                $table->string('dispositivo', 100)->nullable();
                $table->unsignedBigInteger('registrado_por')->nullable();
                $table->boolean('activo')->default(true);
                $table->timestamp('ultima_verificacion_en')->nullable();
                $table->timestamps();

                $table->index('cliente_id', 'idx_cli_biom_cliente');
            });
        }

        // 8. Crear biometria_verificaciones_log
        if (!Schema::hasTable('biometria_verificaciones_log')) {
            Schema::create('biometria_verificaciones_log', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('cliente_id');
                $table->unsignedBigInteger('credito_prendario_id')->nullable();
                $table->string('contexto', 50);
                $table->string('resultado', 20);
                $table->decimal('score', 6, 2)->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->unsignedBigInteger('sucursal_id')->nullable();
                $table->string('dispositivo', 100)->nullable();
                $table->string('observaciones', 255)->nullable();
                $table->timestamps();

                $table->index('cliente_id', 'idx_biom_log_cli');
            });
        }

        // 9. Configuraciones por defecto para biometría (opt-in)
        if (Schema::hasTable('configuraciones_sistema')) {
            $defaults = [
                [
                    'clave' => 'biometria_habilitada',
                    'valor' => 'false',
                    'tipo' => 'boolean',
                    'grupo' => 'seguridad',
                    'descripcion' => 'Habilita la verificación biométrica / huella digital (opcional)',
                    'editable_por_usuario' => true,
                ],
                [
                    'clave' => 'biometria_umbral_alto_valor',
                    'valor' => '5000',
                    'tipo' => 'float',
                    'grupo' => 'seguridad',
                    'descripcion' => 'Monto mínimo (GTQ) para solicitar huella en empeños de alto valor',
                    'editable_por_usuario' => true,
                ],
                [
                    'clave' => 'biometria_lector_url',
                    'valor' => 'http://127.0.0.1:18420',
                    'tipo' => 'string',
                    'grupo' => 'seguridad',
                    'descripcion' => 'URL del servicio/bridge local del lector biométrico (Electron)',
                    'editable_por_usuario' => true,
                ],
            ];

            foreach ($defaults as $item) {
                $existe = DB::table('configuraciones_sistema')->where('clave', $item['clave'])->exists();
                if (!$existe) {
                    DB::table('configuraciones_sistema')->insert(array_merge($item, [
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]));
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('biometria_verificaciones_log');
        Schema::dropIfExists('cliente_biometrias');
        Schema::dropIfExists('ticket_comentarios');
        Schema::dropIfExists('credito_reestructuraciones');

        if (Schema::hasTable('credito_desembolso_medios')) {
            Schema::table('credito_desembolso_medios', function (Blueprint $table) {
                foreach (['banco_movimiento_id', 'caja_movimiento_id', 'diario_id', 'beneficiario'] as $col) {
                    if (Schema::hasColumn('credito_desembolso_medios', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('notificaciones_sistema')) {
            Schema::table('notificaciones_sistema', function (Blueprint $table) {
                foreach (['prioridad', 'url_modulo', 'datos_extra'] as $col) {
                    if (Schema::hasColumn('notificaciones_sistema', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('metas_mensuales')) {
            Schema::table('metas_mensuales', function (Blueprint $table) {
                foreach (['notas', 'creado_por'] as $col) {
                    if (Schema::hasColumn('metas_mensuales', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('configuraciones_sistema')) {
            DB::table('configuraciones_sistema')
                ->whereIn('clave', ['biometria_habilitada', 'biometria_umbral_alto_valor', 'biometria_lector_url'])
                ->delete();
        }
    }
};
