<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('sistema_modulos')) {
            Schema::create('sistema_modulos', function (Blueprint $table) {
                $table->id();
                $table->string('modulo_key', 60)->unique();
                $table->string('nombre', 120);
                $table->string('grupo', 60)->default('General');
                $table->string('descripcion', 255)->nullable();
                $table->boolean('activo')->default(true);
                $table->date('vence_el')->nullable();
                $table->unsignedBigInteger('actualizado_por')->nullable();
                $table->timestamps();
            });
        }

        $ahora = now();
        $modulos = [
            ['modulo_key' => 'bancos', 'nombre' => 'Bancos y Conciliación', 'grupo' => 'Finanzas y Tesorería', 'descripcion' => 'Catálogo bancario, emisión de cheques, depósitos y conciliación'],
            ['modulo_key' => 'compras_operativas', 'nombre' => 'Proveedores, CxP y FEL', 'grupo' => 'Finanzas y Tesorería', 'descripcion' => 'Proveedores operativos, cuentas por pagar, notas de crédito y retenciones'],
            ['modulo_key' => 'activos_fijos', 'nombre' => 'Activos Fijos', 'grupo' => 'Finanzas y Tesorería', 'descripcion' => 'Maestro de activos propios, bandeja depreciable y depreciación fiscal'],
            ['modulo_key' => 'nominas', 'nombre' => 'Nóminas y RRHH', 'grupo' => 'Finanzas y Tesorería', 'descripcion' => 'Empleados, planillas, prestaciones Guatemala, pólizas y reportes IGSS/Mintrab'],
            ['modulo_key' => 'contabilidad', 'nombre' => 'Contabilidad', 'grupo' => 'Finanzas y Tesorería', 'descripcion' => 'Nomenclatura, diario, cierres mensuales y estados financieros'],
            ['modulo_key' => 'cumplimiento', 'nombre' => 'Cumplimiento IVE / PLA', 'grupo' => 'Control y Cumplimiento', 'descripcion' => 'RTE, KYC, PEP/CPE, expedientes RTS y monitoreo transaccional'],
            ['modulo_key' => 'metas', 'nombre' => 'Metas KPI', 'grupo' => 'Gestión Operativa', 'descripcion' => 'Metas mensuales y seguimiento de avance por usuario/sucursal'],
            ['modulo_key' => 'cotizaciones', 'nombre' => 'Cotizaciones', 'grupo' => 'Operaciones', 'descripcion' => 'Cotizaciones de empeño y venta'],
            ['modulo_key' => 'transferencias', 'nombre' => 'Transferencias de Prendas', 'grupo' => 'Operaciones', 'descripcion' => 'Traslados de prendas entre sucursales'],
            ['modulo_key' => 'compras', 'nombre' => 'Compras (Prendas)', 'grupo' => 'Operaciones', 'descripcion' => 'Compras directas de artículos/prendas'],
            ['modulo_key' => 'ventas', 'nombre' => 'Ventas', 'grupo' => 'Operaciones', 'descripcion' => 'Ventas de contado, crédito y apartados'],
            ['modulo_key' => 'simulador', 'nombre' => 'Simulador', 'grupo' => 'Operaciones', 'descripcion' => 'Simulador de créditos prendarios'],
            ['modulo_key' => 'boveda', 'nombre' => 'Bóveda', 'grupo' => 'Caja y Tesorería', 'descripcion' => 'Control de bóvedas y traslados con caja'],
            ['modulo_key' => 'otros_gastos', 'nombre' => 'Otros Gastos', 'grupo' => 'Caja y Tesorería', 'descripcion' => 'Ingresos y egresos adicionales de caja chica'],
            ['modulo_key' => 'recibos', 'nombre' => 'Recibos', 'grupo' => 'Caja y Tesorería', 'descripcion' => 'Consulta, reimpresión y anulación de recibos'],
            ['modulo_key' => 'reportes', 'nombre' => 'Reportes', 'grupo' => 'Control y Cumplimiento', 'descripcion' => 'Centro de reportes PDF y Excel'],
            ['modulo_key' => 'migracion', 'nombre' => 'Migración de Datos', 'grupo' => 'Administración', 'descripcion' => 'Importación masiva histórica desde Excel'],
        ];

        foreach ($modulos as $mod) {
            if (!DB::table('sistema_modulos')->where('modulo_key', $mod['modulo_key'])->exists()) {
                DB::table('sistema_modulos')->insert(array_merge($mod, [
                    'activo' => true,
                    'vence_el' => null,
                    'actualizado_por' => null,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]));
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sistema_modulos');
    }
};
