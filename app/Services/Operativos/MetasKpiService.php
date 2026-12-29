<?php

namespace App\Services\Operativos;

use App\Models\Operativos\MetaMensual;
use App\Services\AuditoriaService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MetasKpiService
{
    public function listarConAvance(int $anio, int $mes, ?int $sucursalId = null, ?int $userId = null): array
    {
        $inicio = Carbon::createFromDate($anio, $mes, 1)->startOfMonth();
        $fin = $inicio->copy()->endOfMonth();

        $metas = MetaMensual::with(['sucursal:id,nombre', 'usuario:id,name,email'])
            ->where('anio', $anio)
            ->where('mes', $mes)
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->orderBy('sucursal_id')
            ->orderBy('user_id')
            ->get();

        $filas = [];
        foreach ($metas as $m) {
            $reales = $this->calcularReales($inicio, $fin, $m->sucursal_id, $m->user_id);

            $mCol = (float) $m->meta_colocacion;
            $mRef = (float) $m->meta_refrendos;
            $mRec = (float) $m->meta_recuperacion;
            $mVen = (float) $m->meta_ventas;

            $pctCol = $this->pct($reales['colocacion'], $mCol);
            $pctRef = $this->pct($reales['refrendos'], $mRef);
            $pctRec = $this->pct($reales['recuperacion'], $mRec);
            $pctVen = $this->pct($reales['ventas'], $mVen);

            $metaTotal = $mCol + $mRef + $mRec + $mVen;
            $realTotal = $reales['colocacion'] + $reales['refrendos'] + $reales['recuperacion'] + $reales['ventas'];
            $pctGlobal = $this->pct($realTotal, $metaTotal);

            $filas[] = [
                'id' => $m->id,
                'anio' => $m->anio,
                'mes' => $m->mes,
                'sucursal_id' => $m->sucursal_id,
                'sucursal_nombre' => $m->sucursal?->nombre ?? 'Todas las sucursales',
                'user_id' => $m->user_id,
                'usuario_nombre' => $m->usuario?->name ?? 'Toda la sucursal',
                'meta_colocacion' => $mCol,
                'real_colocacion' => $reales['colocacion'],
                'pct_colocacion' => $pctCol,
                'meta_refrendos' => $mRef,
                'real_refrendos' => $reales['refrendos'],
                'pct_refrendos' => $pctRef,
                'meta_recuperacion' => $mRec,
                'real_recuperacion' => $reales['recuperacion'],
                'pct_recuperacion' => $pctRec,
                'meta_ventas' => $mVen,
                'real_ventas' => $reales['ventas'],
                'pct_ventas' => $pctVen,
                'meta_total' => round($metaTotal, 2),
                'real_total' => round($realTotal, 2),
                'pct_global' => $pctGlobal,
                'semaforo' => $this->semaforo($pctGlobal),
                'notas' => $m->notas,
                'alcance' => $m->user_id ? 'usuario' : 'sucursal',
            ];
        }

        $realesPeriodo = $this->calcularReales($inicio, $fin, $sucursalId, $userId);
        $filasMeta = $userId
            ? $filas
            : array_values(array_filter($filas, fn ($fila) => empty($fila['user_id'])));
        if (!$userId && $filasMeta === []) {
            $filasMeta = $filas;
        }

        $totales = [
            'meta_colocacion' => round(array_sum(array_column($filasMeta, 'meta_colocacion')), 2),
            'real_colocacion' => $realesPeriodo['colocacion'],
            'meta_refrendos' => round(array_sum(array_column($filasMeta, 'meta_refrendos')), 2),
            'real_refrendos' => $realesPeriodo['refrendos'],
            'meta_recuperacion' => round(array_sum(array_column($filasMeta, 'meta_recuperacion')), 2),
            'real_recuperacion' => $realesPeriodo['recuperacion'],
            'meta_ventas' => round(array_sum(array_column($filasMeta, 'meta_ventas')), 2),
            'real_ventas' => $realesPeriodo['ventas'],
        ];
        $metaGlobal = $totales['meta_colocacion'] + $totales['meta_refrendos'] + $totales['meta_recuperacion'] + $totales['meta_ventas'];
        $realGlobal = $totales['real_colocacion'] + $totales['real_refrendos'] + $totales['real_recuperacion'] + $totales['real_ventas'];

        return [
            'anio' => $anio,
            'mes' => $mes,
            'totales' => array_merge($totales, [
                'pct_colocacion' => $this->pct($totales['real_colocacion'], $totales['meta_colocacion']),
                'pct_refrendos' => $this->pct($totales['real_refrendos'], $totales['meta_refrendos']),
                'pct_recuperacion' => $this->pct($totales['real_recuperacion'], $totales['meta_recuperacion']),
                'pct_ventas' => $this->pct($totales['real_ventas'], $totales['meta_ventas']),
                'pct_global' => $this->pct($realGlobal, $metaGlobal),
                'semaforo' => $this->semaforo($this->pct($realGlobal, $metaGlobal)),
            ]),
            'reales_periodo' => $realesPeriodo,
            'data' => $filas,
        ];
    }

    public function guardar(array $data, ?int $creadoPor = null): MetaMensual
    {
        $meta = MetaMensual::updateOrCreate(
            [
                'anio' => (int) $data['anio'],
                'mes' => (int) $data['mes'],
                'sucursal_id' => !empty($data['sucursal_id']) ? (int) $data['sucursal_id'] : null,
                'user_id' => !empty($data['user_id']) ? (int) $data['user_id'] : null,
            ],
            [
                'meta_colocacion' => round((float) ($data['meta_colocacion'] ?? 0), 2),
                'meta_refrendos' => round((float) ($data['meta_refrendos'] ?? 0), 2),
                'meta_recuperacion' => round((float) ($data['meta_recuperacion'] ?? 0), 2),
                'meta_ventas' => round((float) ($data['meta_ventas'] ?? 0), 2),
                'notas' => $data['notas'] ?? null,
                'creado_por' => $creadoPor,
            ]
        );

        AuditoriaService::log(
            modulo: 'metas',
            accion: 'guardar',
            tabla: 'metas_mensuales',
            registroId: (string) $meta->id,
            datosNuevos: $meta->toArray(),
            descripcion: "Meta mensual {$meta->mes}/{$meta->anio} guardada"
        );

        return $meta->load(['sucursal:id,nombre', 'usuario:id,name,email']);
    }

    public function actualizar(int $id, array $data): MetaMensual
    {
        $meta = MetaMensual::findOrFail($id);
        $anteriores = $meta->toArray();

        $meta->fill([
            'meta_colocacion' => array_key_exists('meta_colocacion', $data) ? round((float) $data['meta_colocacion'], 2) : $meta->meta_colocacion,
            'meta_refrendos' => array_key_exists('meta_refrendos', $data) ? round((float) $data['meta_refrendos'], 2) : $meta->meta_refrendos,
            'meta_recuperacion' => array_key_exists('meta_recuperacion', $data) ? round((float) $data['meta_recuperacion'], 2) : $meta->meta_recuperacion,
            'meta_ventas' => array_key_exists('meta_ventas', $data) ? round((float) $data['meta_ventas'], 2) : $meta->meta_ventas,
            'notas' => array_key_exists('notas', $data) ? $data['notas'] : $meta->notas,
            'sucursal_id' => array_key_exists('sucursal_id', $data) ? ($data['sucursal_id'] ?: null) : $meta->sucursal_id,
            'user_id' => array_key_exists('user_id', $data) ? ($data['user_id'] ?: null) : $meta->user_id,
        ]);
        $meta->save();

        AuditoriaService::log(
            modulo: 'metas',
            accion: 'actualizar',
            tabla: 'metas_mensuales',
            registroId: (string) $meta->id,
            datosAnteriores: $anteriores,
            datosNuevos: $meta->toArray(),
            descripcion: "Meta mensual {$meta->mes}/{$meta->anio} actualizada"
        );

        return $meta->load(['sucursal:id,nombre', 'usuario:id,name,email']);
    }

    public function eliminar(int $id): void
    {
        $meta = MetaMensual::findOrFail($id);
        $anteriores = $meta->toArray();
        $meta->delete();

        AuditoriaService::log(
            modulo: 'metas',
            accion: 'eliminar',
            tabla: 'metas_mensuales',
            registroId: (string) $id,
            datosAnteriores: $anteriores,
            descripcion: "Meta mensual {$anteriores['mes']}/{$anteriores['anio']} eliminada"
        );
    }

    private function calcularReales(Carbon $inicio, Carbon $fin, ?int $sucursalId, ?int $userId): array
    {
        $iniStr = $inicio->toDateString();
        $finStr = $fin->toDateString();

        $colocacion = 0.0;
        if (Schema::hasTable('creditos_prendarios')) {
            $q = DB::table('creditos_prendarios')
                ->whereBetween('fecha_desembolso', [$iniStr, $finStr . ' 23:59:59'])
                ->whereNotIn('estado', ['anulado', 'rechazado']);
            if (Schema::hasColumn('creditos_prendarios', 'deleted_at')) {
                $q->whereNull('deleted_at');
            }
            if ($sucursalId) {
                $q->where('sucursal_id', $sucursalId);
            }
            if ($userId) {
                $this->filtrarColocacionPorUsuario($q, $userId);
            }
            $colocacion = round((float) $q->sum('monto_desembolsado'), 2);
        }

        $refrendos = 0.0;
        $recuperacion = 0.0;
        if (Schema::hasTable('credito_movimientos')) {
            $baseMov = DB::table('credito_movimientos')
                ->whereBetween('fecha_movimiento', [$iniStr, $finStr . ' 23:59:59'])
                ->where('estado', 'activo');
            if (Schema::hasColumn('credito_movimientos', 'deleted_at')) {
                $baseMov->whereNull('deleted_at');
            }
            if ($sucursalId) {
                $baseMov->where('sucursal_id', $sucursalId);
            }
            if ($userId) {
                $baseMov->where('usuario_id', $userId);
            }

            $refrendos = round((float) (clone $baseMov)
                ->whereIn('tipo_movimiento', ['renovacion', 'refrendo'])
                ->sum('monto_total'), 2);

            $recuperacion = round((float) (clone $baseMov)
                ->whereIn('tipo_movimiento', ['pago', 'pago_parcial', 'pago_total', 'pago_cuota', 'liquidacion', 'abono'])
                ->sum('monto_total'), 2);
        }

        $ventas = 0.0;
        if (Schema::hasTable('ventas')) {
            $colTotal = Schema::hasColumn('ventas', 'total_final') ? 'total_final' : 'precio_final';
            $colFecha = Schema::hasColumn('ventas', 'fecha_venta') ? 'fecha_venta' : 'created_at';
            $colVendedor = Schema::hasColumn('ventas', 'vendedor_id')
                ? 'vendedor_id'
                : (Schema::hasColumn('ventas', 'usuario_id') ? 'usuario_id' : null);

            $qv = DB::table('ventas')
                ->whereBetween($colFecha, [$iniStr, $finStr . ' 23:59:59'])
                ->whereNotIn('estado', ['cancelada', 'anulada']);
            if (Schema::hasColumn('ventas', 'deleted_at')) {
                $qv->whereNull('deleted_at');
            }
            if ($sucursalId && Schema::hasColumn('ventas', 'sucursal_id')) {
                $qv->where('sucursal_id', $sucursalId);
            }
            if ($userId && $colVendedor) {
                $qv->where($colVendedor, $userId);
            }
            $ventas = round((float) $qv->sum($colTotal), 2);
        }

        return [
            'colocacion' => $colocacion,
            'refrendos' => $refrendos,
            'recuperacion' => $recuperacion,
            'ventas' => $ventas,
        ];
    }

    public function listarUsuarios(?int $sucursalId = null, ?string $rolAuth = null): array
    {
        $query = DB::table('users')
            ->select(['id', 'name', 'username', 'rol', 'sucursal_id'])
            ->where('activo', true)
            ->orderBy('name');

        if ($rolAuth !== 'superadmin') {
            $query->where('rol', '!=', 'superadmin');
        }

        if ($sucursalId) {
            $query->where(function ($q) use ($sucursalId) {
                $q->where('sucursal_id', $sucursalId)->orWhereNull('sucursal_id');
            });
        }

        return $query->get()->map(fn ($u) => [
            'id' => (int) $u->id,
            'name' => $u->name,
            'username' => $u->username,
            'rol' => $u->rol,
            'sucursal_id' => $u->sucursal_id ? (int) $u->sucursal_id : null,
        ])->all();
    }

    private function filtrarColocacionPorUsuario($query, int $userId): void
    {
        $tieneTasador = Schema::hasColumn('creditos_prendarios', 'tasador_id');
        $tieneCajero = Schema::hasColumn('creditos_prendarios', 'cajero_id');
        $tieneAnalista = Schema::hasColumn('creditos_prendarios', 'analista_id');

        $query->where(function ($sub) use ($userId, $tieneTasador, $tieneCajero, $tieneAnalista) {
            if ($tieneTasador) {
                $sub->where('tasador_id', $userId);
            }

            if ($tieneCajero) {
                $metodo = $tieneTasador ? 'orWhere' : 'where';
                $sub->{$metodo}(function ($cajero) use ($userId, $tieneTasador) {
                    if ($tieneTasador) {
                        $cajero->whereNull('tasador_id');
                    }
                    $cajero->where('cajero_id', $userId);
                });
            }

            if ($tieneAnalista) {
                $sub->orWhere(function ($analista) use ($userId, $tieneTasador, $tieneCajero) {
                    if ($tieneTasador) {
                        $analista->whereNull('tasador_id');
                    }
                    if ($tieneCajero) {
                        $analista->whereNull('cajero_id');
                    }
                    $analista->where('analista_id', $userId);
                });
            }
        });
    }

    private function pct(float $real, float $meta): float
    {
        if ($meta <= 0) {
            return $real > 0 ? 100.0 : 0.0;
        }
        return round(($real / $meta) * 100, 1);
    }

    private function semaforo(float $pct): string
    {
        if ($pct >= 90) {
            return 'VERDE';
        }
        if ($pct >= 60) {
            return 'AMARILLO';
        }
        return 'ROJO';
    }
}
