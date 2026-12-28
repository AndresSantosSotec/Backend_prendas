<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ==================== FASE 3: PROVEEDORES, COMPRAS OPERATIVAS, CXP, FEL ====================
        if (!Schema::hasTable('proveedores')) {
            Schema::create('proveedores', function (Blueprint $table) {
                $table->id();
                $table->string('nit', 30)->index();
                $table->string('razon_social', 180);
                $table->string('nombre_comercial', 180)->nullable();
                $table->string('regimen_fiscal', 80)->default('General IVA');
                $table->string('telefono', 40)->nullable();
                $table->string('direccion', 255)->nullable();
                $table->string('email', 120)->nullable();
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('compras_operativas')) {
            Schema::create('compras_operativas', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('proveedor_id');
                $table->unsignedBigInteger('sucursal_id')->nullable();
                $table->string('serie', 30)->nullable();
                $table->string('numero_factura', 60);
                $table->date('fecha_factura');
                $table->date('fecha_vencimiento')->nullable();
                $table->enum('condicion_pago', ['CONTADO', 'CREDITO'])->default('CONTADO');
                $table->enum('clasificacion', ['BIEN', 'SERVICIO', 'MIXTO'])->default('SERVICIO');
                $table->decimal('base_imponible', 14, 2)->default(0.00);
                $table->decimal('iva', 14, 2)->default(0.00);
                $table->decimal('exento', 14, 2)->default(0.00);
                $table->decimal('total', 14, 2)->default(0.00);
                $table->decimal('saldo_pendiente', 14, 2)->default(0.00);
                $table->enum('estado', ['PENDIENTE', 'PARCIAL', 'PAGADA', 'ANULADA'])->default('PAGADA');
                $table->longText('xml_raw')->nullable();
                $table->unsignedBigInteger('diario_id')->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();

                $table->index(['proveedor_id', 'estado'], 'idx_cmp_op_prov_est');
            });
        }

        if (!Schema::hasTable('compras_operativas_detalles')) {
            Schema::create('compras_operativas_detalles', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('compra_operativa_id');
                $table->string('descripcion', 220);
                $table->enum('tipo', ['BIEN', 'SERVICIO'])->default('SERVICIO');
                $table->decimal('cantidad', 10, 2)->default(1.00);
                $table->decimal('precio_unitario', 14, 2);
                $table->decimal('subtotal', 14, 2);
                $table->unsignedBigInteger('cuenta_contable_id')->nullable();
                $table->boolean('es_depreciable')->default(false);
                $table->unsignedBigInteger('af_categoria_id')->nullable();
                $table->timestamps();

                $table->index('compra_operativa_id', 'idx_cmp_op_det_cmp');
            });
        }

        if (!Schema::hasTable('cxp_abonos')) {
            Schema::create('cxp_abonos', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('compra_operativa_id');
                $table->date('fecha');
                $table->string('forma_pago', 40)->default('transferencia');
                $table->unsignedBigInteger('banco_movimiento_id')->nullable();
                $table->string('referencia', 80)->nullable();
                $table->decimal('monto', 14, 2);
                $table->unsignedBigInteger('diario_id')->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('fel_notas_credito')) {
            Schema::create('fel_notas_credito', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('venta_id');
                $table->string('uuid_original', 80)->nullable();
                $table->string('uuid_ncre', 80)->nullable();
                $table->string('serie_ncre', 30)->nullable();
                $table->string('numero_ncre', 60)->nullable();
                $table->date('fecha_emision');
                $table->decimal('monto', 14, 2);
                $table->string('motivo', 255);
                $table->longText('xml_certificado')->nullable();
                $table->string('estado', 30)->default('CERTIFICADA');
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('retenciones_fiscales')) {
            Schema::create('retenciones_fiscales', function (Blueprint $table) {
                $table->id();
                $table->enum('tipo', ['ISR', 'IVA']);
                $table->enum('sentido', ['SOPORTADA', 'PRACTICADA'])->default('PRACTICADA');
                $table->unsignedBigInteger('proveedor_id')->nullable();
                $table->unsignedBigInteger('compra_operativa_id')->nullable();
                $table->string('numero_constancia', 80);
                $table->date('fecha');
                $table->decimal('base', 14, 2);
                $table->decimal('porcentaje', 6, 2);
                $table->decimal('monto', 14, 2);
                $table->unsignedBigInteger('diario_id')->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
            });
        }

        // ==================== FASE 4: ACTIVOS FIJOS PROPIOS + PUENTE DEPRECIABLE ====================
        if (!Schema::hasTable('af_categorias')) {
            Schema::create('af_categorias', function (Blueprint $table) {
                $table->id();
                $table->string('nombre', 120);
                $table->string('prefijo', 20);
                $table->decimal('porcentaje_depreciacion_anual', 6, 2); // Decreto 10-2012 Art. 27 (5, 20, 25, 33.33, 0)
                $table->unsignedBigInteger('cuenta_activo_id')->nullable();
                $table->unsignedBigInteger('cuenta_gasto_dep_id')->nullable();
                $table->unsignedBigInteger('cuenta_dep_acumulada_id')->nullable();
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('af_bandeja_pendientes')) {
            Schema::create('af_bandeja_pendientes', function (Blueprint $table) {
                $table->id();
                $table->enum('origen_modulo', ['BANCOS', 'COMPRAS_OPERATIVAS', 'OTROS_GASTOS']);
                $table->unsignedBigInteger('origen_id');
                $table->unsignedBigInteger('origen_linea_id')->default(0);
                $table->date('fecha_adquisicion');
                $table->string('descripcion', 240);
                $table->decimal('costo_adquisicion', 14, 2);
                $table->unsignedBigInteger('af_categoria_id')->nullable();
                $table->unsignedBigInteger('proveedor_id')->nullable();
                $table->unsignedBigInteger('sucursal_id')->nullable();
                $table->enum('estado', ['PENDIENTE', 'CAPITALIZADO', 'DESCARTADO'])->default('PENDIENTE');
                $table->unsignedBigInteger('activo_fijo_id')->nullable();
                $table->timestamps();

                $table->unique(['origen_modulo', 'origen_id', 'origen_linea_id'], 'uk_af_bandeja_origen');
            });
        }

        if (!Schema::hasTable('af_activos')) {
            Schema::create('af_activos', function (Blueprint $table) {
                $table->id();
                $table->string('codigo_inventario', 50)->unique();
                $table->unsignedBigInteger('af_categoria_id');
                $table->unsignedBigInteger('sucursal_id')->nullable();
                $table->unsignedBigInteger('proveedor_id')->nullable();
                $table->string('nombre', 180);
                $table->string('descripcion', 255)->nullable();
                $table->string('marca', 80)->nullable();
                $table->string('modelo', 80)->nullable();
                $table->string('serie', 100)->nullable();
                $table->string('ubicacion', 140)->nullable();
                $table->string('responsable_nombre', 160)->nullable();
                $table->unsignedBigInteger('responsable_user_id')->nullable();
                $table->date('fecha_adquisicion');
                $table->decimal('costo_adquisicion', 14, 2);
                $table->decimal('valor_residual', 14, 2)->default(0.00);
                $table->decimal('depreciacion_acumulada', 14, 2)->default(0.00);
                $table->decimal('valor_en_libros', 14, 2)->default(0.00);
                $table->enum('estado', ['ACTIVO', 'MANTENIMIENTO', 'BAJA'])->default('ACTIVO');
                $table->date('fecha_baja')->nullable();
                $table->string('motivo_baja', 255)->nullable();
                $table->decimal('valor_venta_baja', 14, 2)->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('af_movimientos')) {
            Schema::create('af_movimientos', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('activo_fijo_id');
                $table->enum('tipo', ['traslado_sucursal', 'cambio_responsable', 'mantenimiento', 'retorno_mantenimiento', 'mejora', 'baja']);
                $table->date('fecha');
                $table->string('valor_anterior', 180)->nullable();
                $table->string('valor_nuevo', 180)->nullable();
                $table->decimal('monto', 14, 2)->default(0.00);
                $table->string('observaciones', 255)->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('af_depreciaciones')) {
            Schema::create('af_depreciaciones', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('activo_fijo_id');
                $table->unsignedSmallInteger('anio');
                $table->unsignedTinyInteger('mes');
                $table->unsignedSmallInteger('dias_periodo');
                $table->unsignedSmallInteger('dias_anio'); // 365 o 366
                $table->decimal('base_depreciable', 14, 2);
                $table->decimal('monto_depreciacion', 14, 2);
                $table->decimal('depreciacion_acumulada', 14, 2);
                $table->decimal('valor_en_libros', 14, 2);
                $table->unsignedBigInteger('diario_id')->nullable();
                $table->unsignedBigInteger('usuario_id')->nullable();
                $table->timestamps();

                $table->unique(['activo_fijo_id', 'anio', 'mes'], 'uk_af_dep_activo_periodo');
            });
        }

        if (Schema::hasTable('otro_gasto_movimientos')) {
            Schema::table('otro_gasto_movimientos', function (Blueprint $table) {
                if (!Schema::hasColumn('otro_gasto_movimientos', 'es_depreciable')) {
                    $table->boolean('es_depreciable')->default(false);
                }
                if (!Schema::hasColumn('otro_gasto_movimientos', 'af_categoria_id')) {
                    $table->unsignedBigInteger('af_categoria_id')->nullable();
                }
                if (!Schema::hasColumn('otro_gasto_movimientos', 'proveedor_id')) {
                    $table->unsignedBigInteger('proveedor_id')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('af_depreciaciones');
        Schema::dropIfExists('af_movimientos');
        Schema::dropIfExists('af_activos');
        Schema::dropIfExists('af_bandeja_pendientes');
        Schema::dropIfExists('af_categorias');
        Schema::dropIfExists('retenciones_fiscales');
        Schema::dropIfExists('fel_notas_credito');
        Schema::dropIfExists('cxp_abonos');
        Schema::dropIfExists('compras_operativas_detalles');
        Schema::dropIfExists('compras_operativas');
        Schema::dropIfExists('proveedores');
    }
};
