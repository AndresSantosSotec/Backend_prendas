<?php

namespace App\Services\Bancos;

use App\Models\Bancos\BancoMovimiento;
use App\Models\Contabilidad\CtbDiario;
use App\Models\Sucursal;
use App\Models\User;
use InvalidArgumentException;

/**
 * Control de permisos de asignación por agencia/usuario (niveles 0, 1 y 2)
 * y reimpresión de cheques emitidos (paridad Microsystem Plus).
 */
class BancoPermisoAsignacionService
{
    public function nivelAsignacion(?User $user, string $contexto = 'cheques'): int
    {
        if (!$user) {
            return 0;
        }

        if ($contexto === 'transferencias') {
            $nivel = $user->permissionLevel('bancos.asignar_transferencias');
            if ($nivel > 0) {
                return $nivel;
            }
            if ($user->hasPermission('bancos', 'asignar_transferencias_general')) {
                return 2;
            }
            if ($user->hasPermission('bancos', 'asignar_transferencias_agencia')) {
                return 1;
            }
            return 0;
        }

        $nivel = $user->permissionLevel('bancos.asignar_usuarios');
        if ($nivel > 0) {
            return $nivel;
        }
        if ($user->hasPermission('bancos', 'asignar_usuarios_general')) {
            return 2;
        }
        if ($user->hasPermission('bancos', 'asignar_usuarios_agencia')) {
            return 1;
        }

        return 0;
    }

    /**
     * Resuelve la agencia y usuario asignado según el nivel de permiso del usuario autenticado.
     *
     * @return array{sucursal_id: int, usuario_asignado_id: int|null, tipo_asignacion: string, nivel: int}
     */
    public function resolverAgencia(
        ?User $user,
        array $payload,
        string $contexto = 'cheques',
        ?int $sucursalFallback = null
    ): array {
        $nivel = $this->nivelAsignacion($user, $contexto);
        $sucursalPropia = (int) ($user?->sucursal_id ?: $sucursalFallback ?: 0);
        $tipoAsignacion = ($payload['tipo_asignacion'] ?? 'byUser') === 'byAgency' ? 'byAgency' : 'byUser';

        // Nivel 0: Sin permiso -> asigna automáticamente la agencia y usuario autenticado
        if ($nivel === 0) {
            if ($sucursalPropia <= 0) {
                throw new InvalidArgumentException('No tienes una sucursal válida configurada.');
            }
            return [
                'sucursal_id' => $sucursalPropia,
                'usuario_asignado_id' => $user?->id,
                'tipo_asignacion' => 'byUser',
                'nivel' => 0,
            ];
        }

        // Nivel 1: Agencia -> solo usuarios activos de la misma sucursal
        if ($nivel === 1) {
            if ($sucursalPropia <= 0) {
                throw new InvalidArgumentException('No tienes una sucursal válida configurada para asignar.');
            }

            if ($tipoAsignacion === 'byAgency') {
                $sucSolicitada = !empty($payload['sucursal_id']) ? (int) $payload['sucursal_id'] : $sucursalPropia;
                if ($sucSolicitada !== $sucursalPropia) {
                    throw new InvalidArgumentException('Tu permiso de nivel agencia solo permite asignar dentro de tu propia sucursal.');
                }
                return [
                    'sucursal_id' => $sucursalPropia,
                    'usuario_asignado_id' => $user?->id,
                    'tipo_asignacion' => 'byAgency',
                    'nivel' => 1,
                ];
            }

            $usuarioId = !empty($payload['usuario_asignado_id']) ? (int) $payload['usuario_asignado_id'] : (int) ($user?->id ?? 0);
            if ($usuarioId === (int) ($user?->id ?? 0)) {
                return [
                    'sucursal_id' => $sucursalPropia,
                    'usuario_asignado_id' => $user?->id,
                    'tipo_asignacion' => 'byUser',
                    'nivel' => 1,
                ];
            }

            $destino = User::find($usuarioId);
            if (!$destino || !$destino->activo) {
                throw new InvalidArgumentException('El usuario asignado no existe o se encuentra inactivo.');
            }
            if ((int) $destino->sucursal_id !== $sucursalPropia) {
                throw new InvalidArgumentException('Tu permiso de nivel agencia solo permite asignar a usuarios activos de tu misma sucursal.');
            }

            return [
                'sucursal_id' => $sucursalPropia,
                'usuario_asignado_id' => (int) $destino->id,
                'tipo_asignacion' => 'byUser',
                'nivel' => 1,
            ];
        }

        // Nivel 2: General -> cualquier agencia o usuario activo del sistema
        if ($tipoAsignacion === 'byAgency') {
            $sucSolicitada = !empty($payload['sucursal_id']) ? (int) $payload['sucursal_id'] : $sucursalPropia;
            if ($sucSolicitada <= 0 || !Sucursal::where('id', $sucSolicitada)->exists()) {
                throw new InvalidArgumentException('Debe seleccionar una sucursal/agencia válida.');
            }
            return [
                'sucursal_id' => $sucSolicitada,
                'usuario_asignado_id' => !empty($payload['usuario_asignado_id']) ? (int) $payload['usuario_asignado_id'] : $user?->id,
                'tipo_asignacion' => 'byAgency',
                'nivel' => 2,
            ];
        }

        $usuarioId = !empty($payload['usuario_asignado_id']) ? (int) $payload['usuario_asignado_id'] : (int) ($user?->id ?? 0);
        if ($usuarioId <= 0) {
            throw new InvalidArgumentException('Debe seleccionar un usuario asignado válido.');
        }

        $destino = User::find($usuarioId);
        if (!$destino || !$destino->activo) {
            throw new InvalidArgumentException('El usuario asignado no existe o se encuentra inactivo.');
        }
        $sucursalDestino = (int) ($destino->sucursal_id ?: 0);
        if ($sucursalDestino <= 0) {
            throw new InvalidArgumentException('El usuario asignado no tiene una sucursal/agencia configurada.');
        }

        return [
            'sucursal_id' => $sucursalDestino,
            'usuario_asignado_id' => (int) $destino->id,
            'tipo_asignacion' => 'byUser',
            'nivel' => 2,
        ];
    }

    public function asignacionPorUsuario(CtbDiario|BancoMovimiento $registro): bool
    {
        $creador = (int) ($registro->usuario_id ?? 0);
        $asignado = (int) ($registro->usuario_asignado_id ?? 0);

        return $creador > 0 && $asignado > 0 && $creador !== $asignado;
    }

    public function puedeReimprimirCheques(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return $user->hasPermission('bancos', 'reimprimir_cheque')
            || $user->hasPermission('bancos', 'cheques.reimprimir');
    }
}
