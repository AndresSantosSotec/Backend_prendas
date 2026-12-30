<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            UserSeeder::class,
            PermissionSeeder::class,
            VentasPermisosSeeder::class, // Permisos ventas (aplicar_descuento, etc.)
            RefrendosPermisosSeeder::class,
            PlanesInteresPermisosSeeder::class,
            SucursalSeeder::class,
            CategoriaProductoSeeder::class,
            CamposDinamicosCategoriaSeeder::class,
            BancosSeeder::class,
            TipoPolizaSeeder::class,
            PlanCuentasSeeder::class,
            ParametrizacionCuentasContablesSeeder::class, // Parametrización de cuentas para operaciones
            PlanesInteresCategoriaSeeder::class,
            VentaCreditoParametrizacionSeeder::class,
            CreateSuperAdminSeeder::class,
            NuevosModulosPermisosSeeder::class,
            ConfiguracionSistemaSeeder::class,
            TbDocSeeder::class,
        ]);

        // Sincronizar catálogo canónico de permisos y roles del sistema de forma idempotente
        if (\Illuminate\Support\Facades\Schema::hasTable('permisos_catalogo')) {
            \Illuminate\Support\Facades\Artisan::call('permisos:sync');
        }
    }
}
