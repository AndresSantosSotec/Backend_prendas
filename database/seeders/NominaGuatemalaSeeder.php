<?php

namespace Database\Seeders;

use App\Models\Nominas\NomActividadCosto;
use App\Models\Nominas\NomConceptoIngreso;
use App\Models\Nominas\NomFrecuenciaPago;
use App\Models\Nominas\NomIgssParametro;
use App\Models\Nominas\NomIsrParametro;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Database\Seeder;

class NominaGuatemalaSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Frecuencias de pago
        $frecuencias = [
            ['codigo' => 'MENSUAL', 'nombre' => 'Mensual (con anticipo opcional)', 'dias_periodo' => 30, 'tipo' => 'MENSUAL', 'pagos_mes' => 1.00, 'porcentaje_anticipo_default' => 40.00],
            ['codigo' => 'QUINCENAL', 'nombre' => 'Quincenal (1ra quincena + fin de mes)', 'dias_periodo' => 15, 'tipo' => 'QUINCENAL', 'pagos_mes' => 2.00, 'porcentaje_anticipo_default' => 50.00],
            ['codigo' => 'CATORCENAL', 'nombre' => 'Catorcenal (cada 14 días)', 'dias_periodo' => 14, 'tipo' => 'CATORCENAL', 'pagos_mes' => 2.17, 'porcentaje_anticipo_default' => 0.00],
            ['codigo' => 'SEMANAL', 'nombre' => 'Semanal', 'dias_periodo' => 7, 'tipo' => 'SEMANAL', 'pagos_mes' => 4.33, 'porcentaje_anticipo_default' => 0.00],
        ];
        foreach ($frecuencias as $f) {
            NomFrecuenciaPago::updateOrCreate(
                ['codigo' => $f['codigo']],
                array_merge($f, ['activo' => true])
            );
        }

        // 2. Tasas IGSS Guatemala vigentes desde 2025-01-01
        $igss = [
            [
                'vigente_desde' => '2025-01-01',
                'regimen' => 'GENERAL',
                'tasa_laboral' => 4.8300,
                'tasa_patronal' => 10.6700,
                'tasa_intecap' => 1.0000,
                'tasa_irtra' => 1.0000,
                'tasa_complemento' => 15.5000,
                'base_minima' => 0.00,
            ],
            [
                'vigente_desde' => '2025-01-01',
                'regimen' => 'SOLO_EMA',
                'tasa_laboral' => 3.0000,
                'tasa_patronal' => 6.6700,
                'tasa_intecap' => 1.0000,
                'tasa_irtra' => 1.0000,
                'tasa_complemento' => 9.6700,
                'base_minima' => 0.00,
            ],
        ];
        foreach ($igss as $row) {
            NomIgssParametro::updateOrCreate(
                ['vigente_desde' => $row['vigente_desde'], 'regimen' => $row['regimen']],
                array_merge($row, ['activo' => true])
            );
        }

        // 3. Parámetros ISR Guatemala (departamento_id = 0 = regla general)
        NomIsrParametro::updateOrCreate(
            ['departamento_id' => 0, 'vigente_desde' => '2025-01-01'],
            [
                'tasa_primer_tramo' => 5.0000,
                'tasa_segundo_tramo' => 7.0000,
                'deduccion_personal' => 48000.00,
                'limite_primer_tramo' => 300000.00,
                'tope_planilla_iva' => 12000.00,
                'activo' => true,
            ]
        );

        // 4. Conceptos de ingreso variable base
        $conceptos = [
            ['codigo' => 'COMISION', 'nombre' => 'Comisiones sobre Ventas/Colocación', 'afecto_igss' => true, 'afecto_isr' => true, 'es_comision' => true],
            ['codigo' => 'BONO_PROD', 'nombre' => 'Bono de Productividad', 'afecto_igss' => true, 'afecto_isr' => true, 'es_comision' => false],
            ['codigo' => 'VIATICO_EXENTO', 'nombre' => 'Viáticos Exentos', 'afecto_igss' => false, 'afecto_isr' => false, 'es_comision' => false],
        ];
        foreach ($conceptos as $c) {
            NomConceptoIngreso::updateOrCreate(
                ['codigo' => $c['codigo']],
                array_merge($c, ['activo' => true])
            );
        }

        // 5. Actividades de costo base
        $actividades = [
            ['codigo' => 'ADMIN', 'nombre' => 'Administración', 'descripcion' => 'Centro de costo administrativo y gerencia'],
            ['codigo' => 'OPER', 'nombre' => 'Operaciones', 'descripcion' => 'Operación de sucursal, caja y valuación'],
            ['codigo' => 'VENT', 'nombre' => 'Ventas', 'descripcion' => 'Sala de ventas y vitrina'],
        ];
        foreach ($actividades as $a) {
            NomActividadCosto::updateOrCreate(
                ['codigo' => $a['codigo']],
                array_merge($a, ['activo' => true])
            );
        }

        // 6. Permisos granulares del módulo de Nóminas
        $acciones = ['ver', 'empleados', 'catalogos', 'parametros', 'pagos', 'vacaciones', 'finiquito', 'contabilizar', 'reportes'];
        $permisoIds = [];
        foreach ($acciones as $accion) {
            $perm = Permission::firstOrCreate(
                ['modulo' => 'nominas', 'accion' => $accion],
                ['descripcion' => ucfirst(str_replace('_', ' ', $accion)) . ' en Nóminas']
            );
            $permisoIds[] = $perm->id;
        }

        $usuarios = User::whereIn('rol', ['superadmin', 'administrador'])->get();
        foreach ($usuarios as $usuario) {
            $usuario->permissions()->syncWithoutDetaching($permisoIds);
        }
    }
}
