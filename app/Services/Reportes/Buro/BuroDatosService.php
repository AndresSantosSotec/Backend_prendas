<?php

namespace App\Services\Reportes\Buro;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BuroDatosService
{
    public const CHUNK = 600;

    private const TIPOS_PAGO = [
        'pago',
        'pago_parcial',
        'pago_total',
        'pago_adelantado',
        'renovacion',
        'refrendo',
        'pago_interes',
        'renovacion_interes',
    ];

    private const ESTADOS_EXCLUIDOS = [
        'solicitado',
        'en_analisis',
        'aprobado',
        'rechazado',
        'cancelado',
        'anulado',
    ];

    public function __construct(private readonly BuroCalculoService $calculo)
    {
    }

    public function codigoInstitucion(int $idBuro): ?string
    {
        if (!Schema::hasTable('tb_infoinstituciones_buro')) {
            return null;
        }

        $codigo = DB::table('tb_infoinstituciones_buro')
            ->where('id_buro', $idBuro)
            ->where('id_institucion', 1)
            ->value('codigo');

        $codigo = trim((string) $codigo);

        return $codigo !== '' ? $codigo : null;
    }

    /**
     * @param  array{fecha_inicio:string, fecha_fin:string, sucursal_id?:?int, region?:?string, asesor_id?:?int, fuente_fondos?:?string, estado?:string, historico?:bool}  $filtros
     * @return array<int, array<string, mixed>>
     */
    public function obtenerCreditos(array $filtros): array
    {
        $fechaInicio = $filtros['fecha_inicio'];
        $fechaFin = $filtros['fecha_fin'];
        $historico = (bool) ($filtros['historico'] ?? false);
        $estadoFiltro = $filtros['estado'] ?? 'todos';

        $query = DB::table('creditos_prendarios as c')
            ->join('clientes as cli', 'cli.id', '=', 'c.cliente_id')
            ->leftJoin('sucursales as s', 's.id', '=', 'c.sucursal_id')
            ->whereNull('c.deleted_at')
            ->whereNotNull('c.fecha_desembolso')
            ->whereDate('c.fecha_desembolso', '<=', $fechaFin)
            ->whereNotIn('c.estado', self::ESTADOS_EXCLUIDOS)
            ->select([
                'c.id',
                'c.numero_credito',
                'c.cliente_id',
                'c.sucursal_id',
                'c.analista_id',
                'c.cajero_id',
                'c.plan_interes_id',
                'c.destino_credito_id',
                'c.estado',
                'c.fecha_desembolso',
                'c.fecha_vencimiento',
                'c.fecha_cancelacion',
                'c.fecha_ultimo_pago',
                'c.monto_desembolsado',
                'c.tipo_interes',
                'c.numero_cuotas',
                'c.monto_cuota',
                'cli.codigo_cliente',
                'cli.nombres',
                'cli.apellidos',
                'cli.dpi',
                'cli.nit',
                'cli.fecha_nacimiento',
                'cli.genero',
                'cli.estado_civil',
                'cli.telefono',
                'cli.telefono_secundario',
                'cli.direccion',
                'cli.municipio',
                'cli.email',
                's.nombre as sucursal_nombre',
                's.departamento as sucursal_departamento',
                's.municipio as sucursal_municipio',
            ]);

        if (Schema::hasColumn('clientes', 'apellido_casada')) {
            $query->addSelect('cli.apellido_casada');
        }
        if (Schema::hasColumn('clientes', 'nacionalidad')) {
            $query->addSelect('cli.nacionalidad');
        }
        if (Schema::hasColumn('clientes', 'no_igss')) {
            $query->addSelect('cli.no_igss');
        }

        if (!empty($filtros['sucursal_id'])) {
            $query->where('c.sucursal_id', (int) $filtros['sucursal_id']);
        }
        if (!empty($filtros['region'])) {
            $query->where('s.departamento', $filtros['region']);
        }
        if (!empty($filtros['asesor_id'])) {
            $asesor = (int) $filtros['asesor_id'];
            $query->where(function ($q) use ($asesor) {
                $q->where('c.analista_id', $asesor)->orWhere('c.cajero_id', $asesor);
            });
        }

        $fuente = trim((string) ($filtros['fuente_fondos'] ?? ''));
        if ($fuente !== '' && !in_array(strtoupper($fuente), ['TODAS', 'PROPIO', '1'], true)) {
            return [];
        }

        $creditos = $query->orderBy('c.id')->get();
        if ($creditos->isEmpty()) {
            return [];
        }

        $ids = $creditos->pluck('id')->map(fn ($id) => (int) $id)->all();
        $pagos = $this->capitalPagadoPorCuenta($ids, $fechaFin);
        $planes = $this->planesPorCuenta($ids);
        $prendas = $this->prendasPorCuenta($ids);
        $catalogos = $this->cargarCatalogos();

        $vigentes = [];
        $cancelados = [];

        foreach ($creditos as $credito) {
            $id = (int) $credito->id;
            $cappag = $this->calculo->capitalPagado((float) ($pagos[$id] ?? 0));
            $desembolsado = (float) $credito->monto_desembolsado;
            $saldo = $this->calculo->saldo($desembolsado, $cappag);
            $cuotas = $planes[$id] ?? [];
            if ($cuotas === [] && $credito->fecha_vencimiento) {
                $cuotas = [[
                    'fecha_vencimiento' => (string) $credito->fecha_vencimiento,
                    'capital' => $desembolsado,
                    'interes' => 0,
                    'otros' => 0,
                ]];
            }

            $fechaOperacion = $credito->fecha_cancelacion ?: $credito->fecha_ultimo_pago;
            $vigente = $this->calculo->esVigente($saldo, $credito->fecha_desembolso, $fechaFin);
            $cancelado = $this->calculo->esCanceladoDelPeriodo($saldo, $fechaOperacion, $fechaInicio, $fechaFin, $historico);

            if (!$vigente && !$cancelado) {
                continue;
            }
            if ($estadoFiltro === 'vigentes' && !$vigente) {
                continue;
            }
            if ($estadoFiltro === 'cancelados' && !$cancelado) {
                continue;
            }

            $capcalafec = $this->calculo->capitalVencidoAcumulado($cuotas, $fechaFin);
            $saldovencido = $this->calculo->saldoVencido($saldo, $capcalafec, $cappag);
            $atraso = $this->calculo->diasAtraso($cuotas, $cappag, $fechaFin, $cancelado);
            $cuotaMes = $this->calculo->cuotaMes($cuotas);
            if ($cuotaMes <= 0) {
                $cuotaMes = (float) $credito->monto_cuota;
            }

            $fila = [
                'id' => $id,
                'ccodcta' => (string) $credito->numero_credito,
                'cliente' => $credito,
                'desembolsado' => $desembolsado,
                'cappag' => $cappag,
                'saldo' => $saldo,
                'saldovencido' => $saldovencido,
                'cuota_mes' => $cuotaMes,
                'atraso' => $atraso,
                'cancelado' => $cancelado,
                'vigente' => $vigente,
                'fecha_desembolso' => (string) $credito->fecha_desembolso,
                'fecha_vencimiento' => (string) $credito->fecha_vencimiento,
                'tipo_interes' => strtolower((string) $credito->tipo_interes),
                'periodo_crediref' => $catalogos['periodos'][strtolower((string) $credito->tipo_interes)]['crediref'] ?? 'M',
                'periodo_transunion' => $catalogos['periodos'][strtolower((string) $credito->tipo_interes)]['transunion'] ?? 'MEN',
                'destino_crediref' => $this->destinoCrediref($credito->destino_credito_id, $catalogos),
                'status_crediref' => $this->statusCrediref($cancelado, $atraso, $catalogos['condiciones']),
                'garantia' => $prendas[$id] ?? $catalogos['garantia_default'],
                'municipio' => $this->resolverMunicipio($credito, $catalogos['municipios']),
            ];

            if ($vigente) {
                $vigentes[] = $fila;
            } else {
                $cancelados[] = $fila;
            }
        }

        return array_merge($vigentes, $cancelados);
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, float>
     */
    private function capitalPagadoPorCuenta(array $ids, string $fechaFin): array
    {
        $resultado = [];
        foreach (array_chunk($ids, self::CHUNK) as $lote) {
            $filas = DB::table('credito_movimientos')
                ->select('credito_prendario_id', DB::raw('SUM(capital) as cappag'))
                ->whereIn('credito_prendario_id', $lote)
                ->where('estado', 'activo')
                ->whereIn('tipo_movimiento', self::TIPOS_PAGO)
                ->whereDate('fecha_movimiento', '<=', $fechaFin)
                ->whereNull('deleted_at')
                ->groupBy('credito_prendario_id')
                ->get();

            foreach ($filas as $fila) {
                $resultado[(int) $fila->credito_prendario_id] = (float) $fila->cappag;
            }
        }

        return $resultado;
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, array<int, array{fecha_vencimiento:string, capital:float, interes:float, otros:float}>>
     */
    private function planesPorCuenta(array $ids): array
    {
        $resultado = [];
        foreach (array_chunk($ids, self::CHUNK) as $lote) {
            $filas = DB::table('credito_plan_pagos')
                ->whereIn('credito_prendario_id', $lote)
                ->whereNull('deleted_at')
                ->whereNotIn('estado', ['cancelada'])
                ->orderBy('fecha_vencimiento')
                ->get([
                    'credito_prendario_id',
                    'fecha_vencimiento',
                    'capital_proyectado',
                    'interes_proyectado',
                    'otros_cargos_proyectados',
                ]);

            foreach ($filas as $fila) {
                $resultado[(int) $fila->credito_prendario_id][] = [
                    'fecha_vencimiento' => Carbon::parse($fila->fecha_vencimiento)->toDateString(),
                    'capital' => (float) $fila->capital_proyectado,
                    'interes' => (float) $fila->interes_proyectado,
                    'otros' => (float) $fila->otros_cargos_proyectados,
                ];
            }
        }

        return $resultado;
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, array{id:int, descripcion:string, valor:float, cod_crediref:string, cod_transunion:string}>
     */
    private function prendasPorCuenta(array $ids): array
    {
        $garantia = Schema::hasTable('tb_tipos_garantias')
            ? DB::table('tb_tipos_garantias')->where('es_default', true)->first()
            : null;

        $codCrediref = $garantia->cod_crediref ?? '099';
        $codTu = $garantia->cod_transunion ?? 'PRN';
        $resultado = [];

        foreach (array_chunk($ids, self::CHUNK) as $lote) {
            $filas = DB::table('prendas')
                ->whereIn('credito_prendario_id', $lote)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->get(['id', 'credito_prendario_id', 'descripcion', 'valor_tasacion']);

            foreach ($filas as $fila) {
                $creditoId = (int) $fila->credito_prendario_id;
                if (isset($resultado[$creditoId])) {
                    $resultado[$creditoId]['descripcion'] .= ' / ' . (string) $fila->descripcion;
                    $resultado[$creditoId]['valor'] += (float) $fila->valor_tasacion;
                    continue;
                }
                $resultado[$creditoId] = [
                    'id' => (int) $fila->id,
                    'descripcion' => (string) $fila->descripcion,
                    'valor' => (float) $fila->valor_tasacion,
                    'cod_crediref' => $codCrediref,
                    'cod_transunion' => $codTu,
                ];
            }
        }

        return $resultado;
    }

    private function cargarCatalogos(): array
    {
        $periodos = [];
        if (Schema::hasTable('tb_cre_periodos')) {
            foreach (DB::table('tb_cre_periodos')->get() as $fila) {
                $periodos[$fila->cod_msplus] = [
                    'crediref' => $fila->cod_crediref,
                    'transunion' => $fila->cod_transunion,
                ];
            }
        }

        $condiciones = Schema::hasTable('tb_condicioncredito')
            ? DB::table('tb_condicioncredito')->orderBy('min_dia')->get()
            : collect();

        $destinos = Schema::hasTable('tb_destinos_creditos')
            ? DB::table('tb_destinos_creditos')->get()->keyBy('id')
            : collect();

        $destinoDefault = Schema::hasTable('tb_destinos_creditos')
            ? (DB::table('tb_destinos_creditos')->where('es_default', true)->value('cod_crediref') ?: '001')
            : '001';

        $garantia = Schema::hasTable('tb_tipos_garantias')
            ? DB::table('tb_tipos_garantias')->where('es_default', true)->first()
            : null;

        $municipios = Schema::hasTable('tb_municipios')
            ? DB::table('tb_municipios')->get()
            : collect();

        return [
            'periodos' => $periodos,
            'condiciones' => $condiciones,
            'destinos' => $destinos,
            'destino_default' => $destinoDefault,
            'garantia_default' => [
                'id' => 0,
                'descripcion' => '',
                'valor' => 0,
                'cod_crediref' => $garantia->cod_crediref ?? '099',
                'cod_transunion' => $garantia->cod_transunion ?? 'AVAL',
            ],
            'municipios' => $municipios,
        ];
    }

    private function destinoCrediref($destinoId, array $catalogos): string
    {
        if ($destinoId && isset($catalogos['destinos'][$destinoId])) {
            return (string) $catalogos['destinos'][$destinoId]->cod_crediref;
        }

        return (string) $catalogos['destino_default'];
    }

    private function statusCrediref(bool $cancelado, int $atraso, $condiciones): string
    {
        if ($cancelado) {
            return 'X';
        }
        if ($atraso <= 0) {
            return '0';
        }
        foreach ($condiciones as $condicion) {
            if ($atraso >= (int) $condicion->min_dia && $atraso <= (int) $condicion->max_dia) {
                return (string) $condicion->cod_crediref;
            }
        }

        return '7';
    }

    private function resolverMunicipio(object $credito, $municipios): array
    {
        $nombre = trim((string) ($credito->municipio ?: $credito->sucursal_municipio ?: ''));
        $departamento = trim((string) ($credito->sucursal_departamento ?: ''));
        $normalizado = mb_strtolower(BuroFormato::sinTildes($nombre), 'UTF-8');

        foreach ($municipios as $municipio) {
            $candidato = mb_strtolower(BuroFormato::sinTildes((string) $municipio->nombre), 'UTF-8');
            if ($normalizado !== '' && $candidato === $normalizado) {
                return [
                    'nombre' => (string) $municipio->nombre,
                    'departamento' => (string) ($municipio->departamento ?: $departamento),
                    'cod_crediref' => (string) ($municipio->cod_crediref ?: '10001'),
                ];
            }
        }

        return [
            'nombre' => $nombre,
            'departamento' => $departamento,
            'cod_crediref' => '10001',
        ];
    }
}
