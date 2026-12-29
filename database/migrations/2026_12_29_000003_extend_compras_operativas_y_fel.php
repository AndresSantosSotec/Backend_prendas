<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('compras_operativas')) {
            Schema::table('compras_operativas', function (Blueprint $table) {
                if (!Schema::hasColumn('compras_operativas', 'uuid_dte')) {
                    $table->string('uuid_dte', 80)->nullable();
                }
                if (!Schema::hasColumn('compras_operativas', 'forma_pago')) {
                    $table->string('forma_pago', 40)->nullable();
                }
                if (!Schema::hasColumn('compras_operativas', 'cuenta_bancaria_id')) {
                    $table->unsignedBigInteger('cuenta_bancaria_id')->nullable();
                }
                if (!Schema::hasColumn('compras_operativas', 'banco_movimiento_id')) {
                    $table->unsignedBigInteger('banco_movimiento_id')->nullable();
                }
                if (!Schema::hasColumn('compras_operativas', 'caja_movimiento_id')) {
                    $table->unsignedBigInteger('caja_movimiento_id')->nullable();
                }
                if (!Schema::hasColumn('compras_operativas', 'motivo_anulacion')) {
                    $table->string('motivo_anulacion', 255)->nullable();
                }
                if (!Schema::hasColumn('compras_operativas', 'anulado_por')) {
                    $table->unsignedBigInteger('anulado_por')->nullable();
                }
                if (!Schema::hasColumn('compras_operativas', 'anulado_en')) {
                    $table->timestamp('anulado_en')->nullable();
                }
                if (!Schema::hasColumn('compras_operativas', 'diario_anulacion_id')) {
                    $table->unsignedBigInteger('diario_anulacion_id')->nullable();
                }
            });
        }

        if (Schema::hasTable('cxp_abonos')) {
            Schema::table('cxp_abonos', function (Blueprint $table) {
                if (!Schema::hasColumn('cxp_abonos', 'cuenta_bancaria_id')) {
                    $table->unsignedBigInteger('cuenta_bancaria_id')->nullable();
                }
                if (!Schema::hasColumn('cxp_abonos', 'caja_movimiento_id')) {
                    $table->unsignedBigInteger('caja_movimiento_id')->nullable();
                }
            });
        }

        if (Schema::hasTable('fel_notas_credito')) {
            Schema::table('fel_notas_credito', function (Blueprint $table) {
                if (!Schema::hasColumn('fel_notas_credito', 'pdf_path')) {
                    $table->string('pdf_path', 255)->nullable();
                }
                if (!Schema::hasColumn('fel_notas_credito', 'diario_id')) {
                    $table->unsignedBigInteger('diario_id')->nullable();
                }
                if (!Schema::hasColumn('fel_notas_credito', 'error_certificacion')) {
                    $table->text('error_certificacion')->nullable();
                }
                if (!Schema::hasColumn('fel_notas_credito', 'fecha_certificacion')) {
                    $table->timestamp('fecha_certificacion')->nullable();
                }
            });
        }

        if (Schema::hasTable('retenciones_fiscales')) {
            Schema::table('retenciones_fiscales', function (Blueprint $table) {
                if (!Schema::hasColumn('retenciones_fiscales', 'sucursal_id')) {
                    $table->unsignedBigInteger('sucursal_id')->nullable();
                }
                if (!Schema::hasColumn('retenciones_fiscales', 'observaciones')) {
                    $table->string('observaciones', 255)->nullable();
                }
            });
        }

        if (Schema::hasTable('ventas')) {
            Schema::table('ventas', function (Blueprint $table) {
                if (!Schema::hasColumn('ventas', 'fel_anulada')) {
                    $table->boolean('fel_anulada')->default(false);
                }
                if (!Schema::hasColumn('ventas', 'fel_motivo_anulacion')) {
                    $table->string('fel_motivo_anulacion', 255)->nullable();
                }
                if (!Schema::hasColumn('ventas', 'fel_anulacion_xml_path')) {
                    $table->string('fel_anulacion_xml_path', 255)->nullable();
                }
                if (!Schema::hasColumn('ventas', 'fel_anulacion_pdf_path')) {
                    $table->string('fel_anulacion_pdf_path', 255)->nullable();
                }
                if (!Schema::hasColumn('ventas', 'fel_anulado_por')) {
                    $table->unsignedBigInteger('fel_anulado_por')->nullable();
                }
                if (!Schema::hasColumn('ventas', 'fel_anulado_en')) {
                    $table->timestamp('fel_anulado_en')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ventas')) {
            Schema::table('ventas', function (Blueprint $table) {
                foreach (['fel_anulada', 'fel_motivo_anulacion', 'fel_anulacion_xml_path', 'fel_anulacion_pdf_path', 'fel_anulado_por', 'fel_anulado_en'] as $col) {
                    if (Schema::hasColumn('ventas', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('retenciones_fiscales')) {
            Schema::table('retenciones_fiscales', function (Blueprint $table) {
                foreach (['sucursal_id', 'observaciones'] as $col) {
                    if (Schema::hasColumn('retenciones_fiscales', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('fel_notas_credito')) {
            Schema::table('fel_notas_credito', function (Blueprint $table) {
                foreach (['pdf_path', 'diario_id', 'error_certificacion', 'fecha_certificacion'] as $col) {
                    if (Schema::hasColumn('fel_notas_credito', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('cxp_abonos')) {
            Schema::table('cxp_abonos', function (Blueprint $table) {
                foreach (['cuenta_bancaria_id', 'caja_movimiento_id'] as $col) {
                    if (Schema::hasColumn('cxp_abonos', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('compras_operativas')) {
            Schema::table('compras_operativas', function (Blueprint $table) {
                foreach (['uuid_dte', 'forma_pago', 'cuenta_bancaria_id', 'banco_movimiento_id', 'caja_movimiento_id', 'motivo_anulacion', 'anulado_por', 'anulado_en', 'diario_anulacion_id'] as $col) {
                    if (Schema::hasColumn('compras_operativas', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
