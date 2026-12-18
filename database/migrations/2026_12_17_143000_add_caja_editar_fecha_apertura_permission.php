<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Permiso especial opt-in: NO se asigna automáticamente a ningún rol
        // para no alterar el flujo diario de otros clientes de DigiPrenda.
        Permission::firstOrCreate(
            ['modulo' => 'caja', 'accion' => 'editar_fecha_apertura'],
            ['descripcion' => 'Permite seleccionar una fecha personalizada al aperturar caja']
        );
    }

    public function down(): void
    {
        $ids = Permission::query()
            ->where('modulo', 'caja')
            ->where('accion', 'editar_fecha_apertura')
            ->pluck('id');

        if ($ids->isNotEmpty()) {
            DB::table('user_permissions')->whereIn('permission_id', $ids->all())->delete();
            Permission::query()->whereIn('id', $ids->all())->delete();
        }
    }
};
