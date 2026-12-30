<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class SistemaModulo extends Model
{
    public const CACHE_KEY = 'sistema_modulos_mapa';

    public const MODULOS_PROTEGIDOS = [
        'dashboard',
        'auditoria',
        'usuarios',
        'seguridad',
        'perfil',
    ];

    protected $table = 'sistema_modulos';

    protected $fillable = [
        'modulo_key',
        'nombre',
        'grupo',
        'descripcion',
        'activo',
        'vence_el',
        'actualizado_por',
    ];

    protected $casts = [
        'activo' => 'boolean',
        'vence_el' => 'date:Y-m-d',
    ];

    /**
     * Retorna mapa [modulo_key => bool] evaluando activo y fecha opcional de vencimiento.
     */
    public static function mapaActivos(): array
    {
        if (!Schema::hasTable('sistema_modulos')) {
            return [];
        }

        return Cache::remember(self::CACHE_KEY, 300, function () {
            $mapa = [];
            $rows = self::query()->get(['modulo_key', 'activo', 'vence_el']);
            foreach ($rows as $row) {
                $vigente = $row->vence_el === null || !Carbon::parse($row->vence_el)->endOfDay()->isPast();
                $mapa[$row->modulo_key] = (bool) $row->activo && $vigente;
            }
            return $mapa;
        });
    }

    public static function estaActivo(string $moduloKey): bool
    {
        if (in_array($moduloKey, self::MODULOS_PROTEGIDOS, true)) {
            return true;
        }

        $mapa = self::mapaActivos();
        if (!array_key_exists($moduloKey, $mapa)) {
            return true;
        }

        return (bool) $mapa[$moduloKey];
    }

    public static function limpiarCache(): void
    {
        Cache::forget(self::CACHE_KEY);
        app(\App\Services\Security\PermissionResolverService::class)->invalidarTodos(false);
    }
}
