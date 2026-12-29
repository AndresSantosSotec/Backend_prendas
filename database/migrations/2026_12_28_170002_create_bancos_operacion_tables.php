<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Extender ctb_bancos sin romper nada existente (idempotente, sin ->after() frágil)
        if (Schema::hasTable('ctb_bancos')) {
            Schema::table('ctb_bancos', function (Blueprint $table) {
                if (!Schema::hasColumn('ctb_bancos', 'tb_banco_id')) {
                    $table->unsignedBigInteger('tb_banco_id')->nullable();
                }
                if (!Schema::hasColumn('ctb_bancos', 'codigo_banco')) {
                    $table->string('codigo_banco', 30)->nullable();
                }
                if (!Schema::hasColumn('ctb_bancos', 'nombre_banco')) {
                    $table->string('nombre_banco', 120)->nullable();
                }
                if (!Schema::hasColumn('ctb_bancos', 'abreviatura')) {
                    $table->string('abreviatura', 30)->nullable();
                }
                if (!Schema::hasColumn('ctb_bancos', 'correlativo_cheque_actual')) {
                    $table->unsignedBigInteger('correlativo_cheque_actual')->default(1);
                }
            });
        }

        // Movimientos bancarios: Cheques Voucher, Depósitos, NC, ND, Transferencias
        if (!Schema::hasTable('banco_movimientos')) {
            Schema::create('banco_movimientos', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('cuenta_bancaria_id');
                $table->unsignedBigInteger('sucursal_id')->nullable();
                $table->enum('tipo', [
                    'CHEQUE',
                    'DEPOSITO',
                    'NOTA_CREDITO',
                    'NOTA_DEBITO',
                    'TRANSFERENCIA_SALIDA',
                    'TRANSFERENCIA_ENTRADA',
                ]);
                $table->string('numero_documento', 60);
                $table->date('fecha');
                $table->string('beneficiario', 180)->nullable();
                $table->unsignedBigInteger('proveedor_id')->nullable();
                $table->string('concepto', 255);
                $table->boolean('negociable')->default(true);
                $table->decimal('monto', 14, 2);
                $table->enum('estado', ['EMITIDO', 'ENTREGADO', 'COBRADO_CONCILIADO', 'ANULADO'])->default('EMITIDO');
                $table->boolean('conciliado')->default(false);
                $table->unsignedBigInteger('conciliacion_id')->nullable();
                $table->unsignedBigInteger('diario_id')->nullable();
                $table->unsignedBigInteger('diario_anulacion_id')->nullable();
                $table->unsignedBigInteger('cuenta_destino_id')->nullable();
                $table->string('idempotency_key', 100)->nullable()->unique();
                $table->string('motivo_anulacion', 255)->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->unsignedBigInteger('anulado_por')->nullable();
                $table->timestamp('anulado_en')->nullable();
                $table->timestamps();

                $table->index(['cuenta_bancaria_id', 'fecha'], 'idx_bco_mov_cta_fec');
                $table->index(['cuenta_bancaria_id', 'tipo', 'numero_documento'], 'idx_bco_mov_doc');
            });
        }

        // Detalle multi-línea de cheques / notas de débito (soporta es_depreciable para Activos Fijos)
        if (!Schema::hasTable('banco_movimiento_detalles')) {
            Schema::create('banco_movimiento_detalles', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('banco_movimiento_id');
                $table->unsignedBigInteger('cuenta_contable_id');
                $table->string('descripcion', 200)->nullable();
                $table->decimal('debe', 14, 2)->default(0.00);
                $table->decimal('haber', 14, 2)->default(0.00);
                $table->boolean('es_depreciable')->default(false);
                $table->unsignedBigInteger('af_categoria_id')->nullable();
                $table->timestamps();

                $table->index('banco_movimiento_id', 'idx_bco_det_mov');
            });
        }

        // Cheques recibidos de terceros en compensación
        if (!Schema::hasTable('banco_cheques_recibidos')) {
            Schema::create('banco_cheques_recibidos', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('cuenta_bancaria_id');
                $table->unsignedBigInteger('sucursal_id')->nullable();
                $table->string('numero_cheque', 60);
                $table->string('banco_emisor', 120);
                $table->string('librador', 180)->nullable();
                $table->date('fecha_recepcion');
                $table->date('fecha_resolucion')->nullable();
                $table->decimal('monto', 14, 2);
                $table->enum('estado', ['EN_COMPENSACION', 'ACREDITADO', 'RECHAZADO'])->default('EN_COMPENSACION');
                $table->string('motivo_rechazo', 255)->nullable();
                $table->unsignedBigInteger('diario_id')->nullable();
                $table->unsignedBigInteger('diario_reverso_id')->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();

                $table->index(['cuenta_bancaria_id', 'estado'], 'idx_bco_chq_rec_est');
            });
        }

        // Historial de Conciliaciones Bancarias
        if (!Schema::hasTable('banco_conciliaciones')) {
            Schema::create('banco_conciliaciones', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('cuenta_bancaria_id');
                $table->unsignedSmallInteger('anio');
                $table->unsignedTinyInteger('mes');
                $table->date('fecha_corte');
                $table->decimal('saldo_libros', 14, 2)->default(0.00);
                $table->decimal('saldo_banco', 14, 2)->default(0.00);
                $table->decimal('depositos_transito', 14, 2)->default(0.00);
                $table->decimal('cheques_circulacion', 14, 2)->default(0.00);
                $table->decimal('ajustes', 14, 2)->default(0.00);
                $table->decimal('diferencia', 14, 2)->default(0.00);
                $table->enum('estado', ['BORRADOR', 'CONCILIADA'])->default('BORRADOR');
                $table->text('observaciones')->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();

                $table->unique(['cuenta_bancaria_id', 'anio', 'mes'], 'uk_bco_conc_cta_mes');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('banco_conciliaciones');
        Schema::dropIfExists('banco_cheques_recibidos');
        Schema::dropIfExists('banco_movimiento_detalles');
        Schema::dropIfExists('banco_movimientos');
    }
};
