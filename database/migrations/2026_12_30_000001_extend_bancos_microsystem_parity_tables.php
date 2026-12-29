<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Saldos iniciales mensuales por cuenta bancaria (ctb_saldos_bancos)
        if (!Schema::hasTable('ctb_saldos_bancos')) {
            Schema::create('ctb_saldos_bancos', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('cuenta_bancaria_id');
                $table->unsignedSmallInteger('anio');
                $table->unsignedTinyInteger('mes');
                $table->decimal('saldo_inicial', 14, 2)->default(0.00);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->unique(['cuenta_bancaria_id', 'anio', 'mes'], 'uk_ctb_saldos_bancos_cta_mes');
            });
        }

        // 2. Catálogo de campos adicionales dinámicos para cheques
        if (!Schema::hasTable('banco_catalogo_cheques')) {
            Schema::create('banco_catalogo_cheques', function (Blueprint $table) {
                $table->id();
                $table->string('nombre', 50)->unique();
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        // 3. Valores de campos adicionales por cheque/movimiento
        if (!Schema::hasTable('banco_cheque_adicionales')) {
            Schema::create('banco_cheque_adicionales', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('catalogo_id');
                $table->unsignedBigInteger('banco_movimiento_id');
                $table->string('valor', 50);
                $table->timestamps();

                $table->index('catalogo_id', 'idx_bco_chq_adic_cat');
                $table->index('banco_movimiento_id', 'idx_bco_chq_adic_mov');
                $table->unique(['catalogo_id', 'banco_movimiento_id'], 'uk_bco_chq_adic_cat_mov');
            });
        }

        // 4. Detalle de conciliaciones bancarias (arrastre de cheques en tránsito)
        if (!Schema::hasTable('banco_conciliacion_detalles')) {
            Schema::create('banco_conciliacion_detalles', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('conciliacion_id');
                $table->unsignedBigInteger('diario_id')->nullable();
                $table->unsignedBigInteger('banco_movimiento_id')->nullable();
                $table->boolean('en_transito')->default(false);
                $table->timestamps();

                $table->index('conciliacion_id', 'idx_bco_conc_det_conc');
                $table->index('diario_id', 'idx_bco_conc_det_diario');
                $table->index('banco_movimiento_id', 'idx_bco_conc_det_mov');
            });
        }

        // 5. Extender ctb_diario (sin ->after() para compatibilidad total)
        if (Schema::hasTable('ctb_diario')) {
            Schema::table('ctb_diario', function (Blueprint $table) {
                if (!Schema::hasColumn('ctb_diario', 'cod_aux')) {
                    $table->string('cod_aux', 30)->nullable();
                }
                if (!Schema::hasColumn('ctb_diario', 'doc_banco')) {
                    $table->string('doc_banco', 60)->nullable();
                }
                if (!Schema::hasColumn('ctb_diario', 'usuario_asignado_id')) {
                    $table->unsignedBigInteger('usuario_asignado_id')->nullable();
                }
                if (!Schema::hasColumn('ctb_diario', 'deleted_by')) {
                    $table->unsignedBigInteger('deleted_by')->nullable();
                }
            });
        }

        // 6. Extender ctb_movimientos
        if (Schema::hasTable('ctb_movimientos')) {
            Schema::table('ctb_movimientos', function (Blueprint $table) {
                if (!Schema::hasColumn('ctb_movimientos', 'fuente_fondo_id')) {
                    $table->unsignedBigInteger('fuente_fondo_id')->nullable();
                }
            });
        }

        // 7. Extender banco_movimientos
        if (Schema::hasTable('banco_movimientos')) {
            Schema::table('banco_movimientos', function (Blueprint $table) {
                if (!Schema::hasColumn('banco_movimientos', 'fecha_contable')) {
                    $table->date('fecha_contable')->nullable();
                }
                if (!Schema::hasColumn('banco_movimientos', 'emitido')) {
                    $table->unsignedTinyInteger('emitido')->default(0);
                }
                if (!Schema::hasColumn('banco_movimientos', 'impreso_en')) {
                    $table->timestamp('impreso_en')->nullable();
                }
                if (!Schema::hasColumn('banco_movimientos', 'impreso_por')) {
                    $table->unsignedBigInteger('impreso_por')->nullable();
                }
                if (!Schema::hasColumn('banco_movimientos', 'cantidad_letras')) {
                    $table->string('cantidad_letras', 255)->nullable();
                }
                if (!Schema::hasColumn('banco_movimientos', 'destino')) {
                    $table->string('destino', 255)->nullable();
                }
                if (!Schema::hasColumn('banco_movimientos', 'usuario_asignado_id')) {
                    $table->unsignedBigInteger('usuario_asignado_id')->nullable();
                }
                if (!Schema::hasColumn('banco_movimientos', 'tipo_asignacion')) {
                    $table->string('tipo_asignacion', 20)->nullable();
                }
                if (!Schema::hasColumn('banco_movimientos', 'fuente_fondo_id')) {
                    $table->unsignedBigInteger('fuente_fondo_id')->nullable();
                }
                if (!Schema::hasColumn('banco_movimientos', 'deleted_by')) {
                    $table->unsignedBigInteger('deleted_by')->nullable();
                }
                if (!Schema::hasColumn('banco_movimientos', 'deleted_at')) {
                    $table->softDeletes();
                }
            });
        }

        // 8. Extender banco_cheques_recibidos
        if (Schema::hasTable('banco_cheques_recibidos')) {
            Schema::table('banco_cheques_recibidos', function (Blueprint $table) {
                if (!Schema::hasColumn('banco_cheques_recibidos', 'fecha_deposito')) {
                    $table->date('fecha_deposito')->nullable();
                }
                if (!Schema::hasColumn('banco_cheques_recibidos', 'observacion')) {
                    $table->string('observacion', 255)->nullable();
                }
            });
        }

        // 9. Extender banco_conciliaciones
        if (Schema::hasTable('banco_conciliaciones')) {
            if (DB::getDriverName() === 'sqlite') {
                // En SQLite (RefreshDatabase) recreamos la tabla para ampliar estados sin CHECK restrictivo
                Schema::dropIfExists('banco_conciliaciones');
                Schema::create('banco_conciliaciones', function (Blueprint $table) {
                    $table->id();
                    $table->unsignedBigInteger('cuenta_bancaria_id');
                    $table->unsignedSmallInteger('anio')->nullable();
                    $table->unsignedTinyInteger('mes')->nullable();
                    $table->date('fecha_corte')->nullable();
                    $table->date('fecha_inicio')->nullable();
                    $table->date('fecha_fin')->nullable();
                    $table->decimal('saldo_libros_inicial', 14, 2)->default(0.00);
                    $table->decimal('saldo_libros_final', 14, 2)->default(0.00);
                    $table->decimal('saldo_libros', 14, 2)->default(0.00);
                    $table->decimal('saldo_banco', 14, 2)->default(0.00);
                    $table->decimal('depositos_transito', 14, 2)->default(0.00);
                    $table->decimal('cheques_circulacion', 14, 2)->default(0.00);
                    $table->decimal('ajustes', 14, 2)->default(0.00);
                    $table->decimal('diferencia', 14, 2)->default(0.00);
                    $table->string('estado', 20)->default('BORRADOR');
                    $table->text('observaciones')->nullable();
                    $table->unsignedBigInteger('usuario_id')->nullable();
                    $table->timestamps();

                    $table->unique(['cuenta_bancaria_id', 'anio', 'mes'], 'uk_bco_conc_cta_mes');
                });
            } else {
                Schema::table('banco_conciliaciones', function (Blueprint $table) {
                    if (!Schema::hasColumn('banco_conciliaciones', 'fecha_inicio')) {
                        $table->date('fecha_inicio')->nullable();
                    }
                    if (!Schema::hasColumn('banco_conciliaciones', 'fecha_fin')) {
                        $table->date('fecha_fin')->nullable();
                    }
                    if (!Schema::hasColumn('banco_conciliaciones', 'saldo_libros_inicial')) {
                        $table->decimal('saldo_libros_inicial', 14, 2)->default(0.00);
                    }
                    if (!Schema::hasColumn('banco_conciliaciones', 'saldo_libros_final')) {
                        $table->decimal('saldo_libros_final', 14, 2)->default(0.00);
                    }
                });

                if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                    DB::statement("ALTER TABLE `banco_conciliaciones` MODIFY COLUMN `estado` ENUM('BORRADOR','CONCILIADA','CERRADA') NOT NULL DEFAULT 'BORRADOR'");
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('banco_conciliaciones') && DB::getDriverName() !== 'sqlite') {
            Schema::table('banco_conciliaciones', function (Blueprint $table) {
                foreach (['fecha_inicio', 'fecha_fin', 'saldo_libros_inicial', 'saldo_libros_final'] as $col) {
                    if (Schema::hasColumn('banco_conciliaciones', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('banco_cheques_recibidos')) {
            Schema::table('banco_cheques_recibidos', function (Blueprint $table) {
                foreach (['fecha_deposito', 'observacion'] as $col) {
                    if (Schema::hasColumn('banco_cheques_recibidos', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('banco_movimientos')) {
            Schema::table('banco_movimientos', function (Blueprint $table) {
                $cols = [
                    'fecha_contable',
                    'emitido',
                    'impreso_en',
                    'impreso_por',
                    'cantidad_letras',
                    'destino',
                    'usuario_asignado_id',
                    'tipo_asignacion',
                    'fuente_fondo_id',
                    'deleted_by',
                    'deleted_at',
                ];
                foreach ($cols as $col) {
                    if (Schema::hasColumn('banco_movimientos', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('ctb_movimientos') && Schema::hasColumn('ctb_movimientos', 'fuente_fondo_id')) {
            Schema::table('ctb_movimientos', function (Blueprint $table) {
                $table->dropColumn('fuente_fondo_id');
            });
        }

        if (Schema::hasTable('ctb_diario')) {
            Schema::table('ctb_diario', function (Blueprint $table) {
                foreach (['cod_aux', 'doc_banco', 'usuario_asignado_id', 'deleted_by'] as $col) {
                    if (Schema::hasColumn('ctb_diario', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        Schema::dropIfExists('banco_conciliacion_detalles');
        Schema::dropIfExists('banco_cheque_adicionales');
        Schema::dropIfExists('banco_catalogo_cheques');
        Schema::dropIfExists('ctb_saldos_bancos');
    }
};
