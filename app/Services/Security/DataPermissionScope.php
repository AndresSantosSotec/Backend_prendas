<?php

namespace App\Services\Security;

use App\Models\Security\PermisoDato;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Capa 4 — Permisos de Acceso a Datos (Opt-In / Sin Restricción por Defecto).
 * Si el usuario NO tiene registros para un tipo_permiso, conserva su alcance habitual.
 * Si SÍ tiene registros, filtra estrictamente por esos IDs (en asesor_valuador siempre incluye al propio usuario).
 */
class DataPermissionScope
{
    /** @var array<string, array<string, string[]>> */
    private static array $requestCache = [];

    public static function limpiarCacheRequest(): void
    {
        self::$requestCache = [];
    }

    /**
     * Retorna array de recurso_id permitidos si existe restricción explícita, o null si no hay restricción.
     *
     * @return string[]|null
     */
    public function recursosPermitidos(User $user, string $tipoPermiso): ?array
    {
        if (!in_array($tipoPermiso, PermisoDato::TIPOS_VALIDOS, true)) {
            throw new InvalidArgumentException("Tipo de permiso de datos inválido: '{$tipoPermiso}'.");
        }

        if (!Schema::hasTable('permisos_datos')) {
            return null;
        }

        $uid = (string) $user->id;
        if (!isset(self::$requestCache[$uid])) {
            $rows = PermisoDato::query()
                ->where('user_id', $user->id)
                ->get(['tipo_permiso', 'recurso_id']);

            $grouped = [];
            foreach ($rows as $row) {
                $grouped[$row->tipo_permiso][] = (string) $row->recurso_id;
            }
            self::$requestCache[$uid] = $grouped;
        }

        $lista = self::$requestCache[$uid][$tipoPermiso] ?? [];
        if (empty($lista)) {
            return null;
        }

        if ($tipoPermiso === PermisoDato::TIPO_ASESOR_VALUADOR) {
            if (!in_array($uid, $lista, true)) {
                $lista[] = $uid;
            }
        }

        return array_values(array_unique($lista));
    }

    /**
     * Aplica filtro parametrizado whereIn a cualquier Eloquent Builder o Query Builder.
     */
    public function aplicar($query, User $user, string $tipoPermiso, string $columna)
    {
        $ids = $this->recursosPermitidos($user, $tipoPermiso);
        if ($ids === null) {
            return $query;
        }

        return $query->whereIn($columna, $ids);
    }

    /**
     * Reemplaza atómicamente los recursos permitidos de un usuario para un tipo_permiso.
     *
     * @param array<int|string> $recursoIds
     * @return string[]
     */
    public function sincronizarDatosUsuario(
        int $userId,
        string $tipoPermiso,
        array $recursoIds,
        ?int $createdBy = null
    ): array {
        if (!in_array($tipoPermiso, PermisoDato::TIPOS_VALIDOS, true)) {
            throw new InvalidArgumentException("Tipo de permiso de datos inválido: '{$tipoPermiso}'.");
        }

        $normalizados = array_values(array_unique(array_filter(
            array_map(fn ($v) => trim((string) $v), $recursoIds),
            fn (string $v) => $v !== ''
        )));

        if ($tipoPermiso === PermisoDato::TIPO_ASESOR_VALUADOR) {
            if (in_array((string) $userId, $normalizados, true)) {
                throw new InvalidArgumentException('El propio usuario ya se incluye automáticamente en asesor_valuador; no es necesario auto-asignarse.');
            }
        }

        DB::transaction(function () use ($userId, $tipoPermiso, $normalizados, $createdBy) {
            PermisoDato::where('user_id', $userId)
                ->where('tipo_permiso', $tipoPermiso)
                ->delete();

            foreach ($normalizados as $rid) {
                PermisoDato::create([
                    'user_id' => $userId,
                    'tipo_permiso' => $tipoPermiso,
                    'recurso_id' => $rid,
                    'created_by' => $createdBy,
                ]);
            }
        });

        self::limpiarCacheRequest();
        app(PermissionResolverService::class)->invalidarUsuario($userId);

        return $normalizados;
    }
}
