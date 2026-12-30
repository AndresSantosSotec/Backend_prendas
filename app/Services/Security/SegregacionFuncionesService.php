<?php

namespace App\Services\Security;

use App\Models\Security\Role;
use App\Models\Security\RolPermiso;
use App\Models\User;
use App\Security\PermissionRegistry;

/**
 * Detector de conflictos de segregación de funciones (SoD) para roles, usuarios y verificador CLI.
 */
class SegregacionFuncionesService
{
    /**
     * Evalúa una lista de claves de permiso activas y retorna pares en conflicto deduplicados.
     *
     * @param string[] $clavesActivas
     * @return array<int, array<string, string>>
     */
    public function detectarConflictosEnClaves(array $clavesActivas): array
    {
        $catalogo = PermissionRegistry::catalogo();
        $activas = [];
        foreach ($clavesActivas as $k) {
            $activas[PermissionRegistry::normalizarClave((string) $k)] = true;
        }

        $vistos = [];
        $conflictos = [];

        foreach (array_keys($activas) as $keyA) {
            $defA = $catalogo[$keyA] ?? null;
            $pares = $defA['conflictos_segregacion'] ?? (PermissionRegistry::CONFLICTOS_SEGREGACION[$keyA] ?? []);

            foreach ($pares as $keyB) {
                $keyBCan = PermissionRegistry::normalizarClave((string) $keyB);
                if (!isset($activas[$keyBCan]) || $keyBCan === $keyA) {
                    continue;
                }

                $pair = [$keyA, $keyBCan];
                sort($pair);
                $hash = implode('|', $pair);
                if (isset($vistos[$hash])) {
                    continue;
                }
                $vistos[$hash] = true;

                $labelA = $catalogo[$pair[0]]['label'] ?? $pair[0];
                $labelB = $catalogo[$pair[1]]['label'] ?? $pair[1];

                $conflictos[] = [
                    'permiso_a' => $pair[0],
                    'label_a' => $labelA,
                    'permiso_b' => $pair[1],
                    'label_b' => $labelB,
                    'severidad' => 'warning',
                    'mensaje' => "Posible conflicto de segregación: '{$labelA}' ({$pair[0]}) junto con '{$labelB}' ({$pair[1]}).",
                ];
            }
        }

        return $conflictos;
    }

    public function detectarConflictosRol(Role $role): array
    {
        $claves = RolPermiso::query()
            ->where('role_id', $role->id)
            ->where('nivel', '>', 0)
            ->pluck('permiso_key')
            ->all();

        return $this->detectarConflictosEnClaves($claves);
    }

    public function detectarConflictosUsuario(User $user): array
    {
        $efectivos = app(PermissionResolverService::class)->resolverParaUsuario($user);
        $claves = [];
        foreach ($efectivos['permisos'] as $key => $entry) {
            if ($entry['allowed']) {
                $claves[] = $key;
            }
        }

        return $this->detectarConflictosEnClaves($claves);
    }
}
