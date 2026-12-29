<?php

namespace App\Services\Bancos;

use App\Models\Bancos\BancoCatalogoCheque;
use App\Models\Bancos\BancoChequeAdicional;
use App\Models\Bancos\BancoChequeRecibido;
use App\Models\Bancos\BancoConciliacion;
use App\Models\Bancos\BancoConciliacionDetalle;
use App\Models\Bancos\BancoMovimiento;
use App\Models\Bancos\BancoMovimientoDetalle;
use App\Models\Boveda;
use App\Models\BovedaMovimiento;
use App\Models\Contabilidad\CtbBanco;
use App\Models\Contabilidad\CtbDiario;
use App\Models\Contabilidad\CtbMovimiento;
use App\Models\Contabilidad\CtbNomenclatura;
use App\Models\Contabilidad\CtbSaldoBanco;
use App\Models\Contabilidad\CtbTipoPoliza;
use App\Models\Contabilidad\TbBanco;
use App\Support\Bancos\TiposPolizaBancaria;
use App\Models\Moneda;
use App\Models\MovimientoCaja;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\AuditoriaService;
use App\Services\CajaService;
use App\Services\Contabilidad\PeriodoContableService;
use App\Services\ContabilidadAutomaticaService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

class BancoOperacionService
{
    public function __construct(
        private readonly PeriodoContableService $periodoService,
        private readonly ConciliacionBancariaService $conciliacionService,
        private readonly ContabilidadAutomaticaService $contabilidadService,
        private readonly NumeroALetrasService $numeroALetras,
        private readonly BancoPermisoAsignacionService $permisoAsignacion,
        private readonly SaldoBancoService $saldoBancoService
    ) {
    }

    // ==================== 1. CATÁLOGO DE BANCOS (tb_bancos) ====================

    public function listarBancos(?bool $soloActivos = null)
    {
        return TbBanco::query()
            ->when($soloActivos === true, fn ($q) => $q->where('activo', true))
            ->when($soloActivos === false, fn ($q) => $q->where('activo', false))
            ->orderBy('nombre')
            ->get();
    }

    public function guardarBanco(array $data): TbBanco
    {
        $banco = TbBanco::create([
            'nombre' => trim($data['nombre']),
            'abreviatura' => isset($data['abreviatura']) ? strtoupper(trim($data['abreviatura'])) : null,
            'codigo_local' => isset($data['codigo_local']) ? trim($data['codigo_local']) : null,
            'codigo_swift' => isset($data['codigo_swift']) ? strtoupper(trim($data['codigo_swift'])) : null,
            'activo' => array_key_exists('activo', $data) ? (bool) $data['activo'] : true,
        ]);

        AuditoriaService::log(
            modulo: 'bancos',
            accion: 'crear',
            tabla: 'tb_bancos',
            registroId: (string) $banco->id,
            datosNuevos: $banco->toArray(),
            descripcion: "Banco creado: {$banco->nombre}"
        );

        return $banco;
    }

    public function actualizarBanco(int $id, array $data): TbBanco
    {
        $banco = TbBanco::findOrFail($id);
        $anteriores = $banco->toArray();

        $banco->fill([
            'nombre' => trim($data['nombre']),
            'abreviatura' => array_key_exists('abreviatura', $data)
                ? ($data['abreviatura'] !== null ? strtoupper(trim($data['abreviatura'])) : null)
                : $banco->abreviatura,
            'codigo_local' => array_key_exists('codigo_local', $data) ? $data['codigo_local'] : $banco->codigo_local,
            'codigo_swift' => array_key_exists('codigo_swift', $data)
                ? ($data['codigo_swift'] !== null ? strtoupper(trim($data['codigo_swift'])) : null)
                : $banco->codigo_swift,
            'activo' => array_key_exists('activo', $data) ? (bool) $data['activo'] : $banco->activo,
        ]);
        $banco->save();

        AuditoriaService::log(
            modulo: 'bancos',
            accion: 'actualizar',
            tabla: 'tb_bancos',
            registroId: (string) $banco->id,
            datosAnteriores: $anteriores,
            datosNuevos: $banco->toArray(),
            descripcion: "Banco actualizado: {$banco->nombre}"
        );

        return $banco;
    }

    public function toggleBanco(int $id): TbBanco
    {
        $banco = TbBanco::findOrFail($id);
        $anteriores = $banco->toArray();
        $banco->activo = !$banco->activo;
        $banco->save();

        AuditoriaService::log(
            modulo: 'bancos',
            accion: 'actualizar',
            tabla: 'tb_bancos',
            registroId: (string) $banco->id,
            datosAnteriores: $anteriores,
            datosNuevos: $banco->toArray(),
            descripcion: "Banco " . ($banco->activo ? 'activado' : 'desactivado') . ": {$banco->nombre}"
        );

        return $banco;
    }

    public function eliminarBanco(int $id): void
    {
        $banco = TbBanco::findOrFail($id);

        if (CtbBanco::where('banco_id', $banco->id)->exists()) {
            throw new InvalidArgumentException("No se puede eliminar el banco {$banco->nombre} porque tiene cuentas bancarias asociadas.");
        }

        $anteriores = $banco->toArray();
        $banco->delete();

        AuditoriaService::log(
            modulo: 'bancos',
            accion: 'eliminar',
            tabla: 'tb_bancos',
            registroId: (string) $id,
            datosAnteriores: $anteriores,
            descripcion: "Banco eliminado: {$banco->nombre}"
        );
    }

    // ==================== 2. CUENTAS BANCARIAS (ctb_bancos) ====================

    public function listarCuentas(?int $sucursalId = null, ?string $estado = null)
    {
        return CtbBanco::with([
            'banco:id,nombre,abreviatura,codigo_local,codigo_swift,activo',
            'cuentaContable:id,codigo_cuenta,nombre_cuenta,acepta_movimientos',
            'sucursal:id,nombre',
            'moneda:id,codigo,nombre,simbolo',
        ])
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->when($estado && $estado !== 'todas', fn ($q) => $q->where('estado', $estado))
            ->orderBy('nombre_banco')
            ->orderBy('numero_cuenta')
            ->get();
    }

    public function crearCuentaBancaria(array $data, ?int $userId = null): CtbBanco
    {
        $bancoCatalogo = TbBanco::findOrFail((int) ($data['banco_id'] ?? $data['tb_banco_id']));
        $cuentaContable = $this->validarCuentaDetalle((int) $data['cuenta_contable_id']);

        $sucursalId = $data['sucursal_id']
            ?? Auth::user()?->sucursal_id
            ?? Sucursal::query()->value('id');

        if (!$sucursalId) {
            throw new InvalidArgumentException('No se encontró una sucursal válida para asociar la cuenta bancaria.');
        }

        $monedaId = $data['moneda_id']
            ?? Moneda::where('codigo', 'GTQ')->value('id')
            ?? Moneda::query()->value('id');

        if (!$monedaId) {
            throw new InvalidArgumentException('No se encontró una moneda válida en el sistema.');
        }

        $saldoIni = round((float) ($data['saldo_inicial'] ?? 0), 2);
        $numeroCuenta = trim($data['numero_cuenta']);

        $duplicada = CtbBanco::where('banco_id', $bancoCatalogo->id)
            ->where('numero_cuenta', $numeroCuenta)
            ->exists();
        if ($duplicada) {
            throw new InvalidArgumentException("Ya existe la cuenta {$numeroCuenta} en {$bancoCatalogo->nombre}.");
        }

        $cuenta = CtbBanco::create([
            'banco_id' => $bancoCatalogo->id,
            'tb_banco_id' => $bancoCatalogo->id,
            'codigo_banco' => $bancoCatalogo->codigo_local ?: $bancoCatalogo->abreviatura,
            'nombre_banco' => $bancoCatalogo->nombre,
            'abreviatura' => $bancoCatalogo->abreviatura,
            'cuenta_contable_id' => $cuentaContable->id,
            'sucursal_id' => (int) $sucursalId,
            'moneda_id' => (int) $monedaId,
            'numero_cuenta' => $numeroCuenta,
            'tipo_cuenta' => $data['tipo_cuenta'],
            'saldo_inicial' => $saldoIni,
            'saldo_actual' => $saldoIni,
            'correlativo_cheque_actual' => (int) ($data['correlativo_cheque_actual'] ?? 1),
            'fecha_apertura' => $data['fecha_apertura'] ?? now()->toDateString(),
            'estado' => $data['estado'] ?? 'activa',
            'permite_sobregiros' => (bool) ($data['permite_sobregiros'] ?? false),
            'limite_sobregiro' => round((float) ($data['limite_sobregiro'] ?? 0), 2),
            'observaciones' => $data['observaciones'] ?? null,
        ]);

        AuditoriaService::log(
            modulo: 'bancos',
            accion: 'crear',
            tabla: 'ctb_bancos',
            registroId: (string) $cuenta->id,
            datosNuevos: $cuenta->toArray(),
            descripcion: "Cuenta bancaria creada: {$cuenta->nombre_banco} {$cuenta->numero_cuenta}"
        );

        return $cuenta->load([
            'banco:id,nombre,abreviatura,codigo_local,codigo_swift,activo',
            'cuentaContable:id,codigo_cuenta,nombre_cuenta,acepta_movimientos',
            'sucursal:id,nombre',
            'moneda:id,codigo,nombre,simbolo',
        ]);
    }

    public function actualizarCuentaBancaria(int $id, array $data): CtbBanco
    {
        $cuenta = CtbBanco::findOrFail($id);
        $anteriores = $cuenta->toArray();

        if (!empty($data['cuenta_contable_id'])) {
            $this->validarCuentaDetalle((int) $data['cuenta_contable_id']);
            $cuenta->cuenta_contable_id = (int) $data['cuenta_contable_id'];
        }

        if (!empty($data['banco_id']) || !empty($data['tb_banco_id'])) {
            $bancoCatalogo = TbBanco::findOrFail((int) ($data['banco_id'] ?? $data['tb_banco_id']));
            $cuenta->banco_id = $bancoCatalogo->id;
            $cuenta->tb_banco_id = $bancoCatalogo->id;
            $cuenta->codigo_banco = $bancoCatalogo->codigo_local ?: $bancoCatalogo->abreviatura;
            $cuenta->nombre_banco = $bancoCatalogo->nombre;
            $cuenta->abreviatura = $bancoCatalogo->abreviatura;
        }

        foreach (['sucursal_id', 'moneda_id', 'numero_cuenta', 'tipo_cuenta', 'correlativo_cheque_actual', 'fecha_apertura', 'estado', 'permite_sobregiros', 'limite_sobregiro', 'observaciones'] as $campo) {
            if (array_key_exists($campo, $data) && $data[$campo] !== null) {
                $cuenta->{$campo} = $campo === 'numero_cuenta' ? trim((string) $data[$campo]) : $data[$campo];
            }
        }

        if (array_key_exists('saldo_inicial', $data) && $data['saldo_inicial'] !== null) {
            $nuevoSaldo = round((float) $data['saldo_inicial'], 2);
            $saldoAnterior = round((float) $cuenta->saldo_inicial, 2);
            $delta = round($nuevoSaldo - $saldoAnterior, 2);
            $cuenta->saldo_inicial = $nuevoSaldo;
            $cuenta->saldo_actual = round((float) $cuenta->saldo_actual + $delta, 2);
        }

        $duplicada = CtbBanco::where('banco_id', $cuenta->banco_id)
            ->where('numero_cuenta', $cuenta->numero_cuenta)
            ->where('id', '!=', $cuenta->id)
            ->exists();
        if ($duplicada) {
            throw new InvalidArgumentException("Ya existe otra cuenta con el número {$cuenta->numero_cuenta} en este banco.");
        }

        $cuenta->save();

        AuditoriaService::log(
            modulo: 'bancos',
            accion: 'actualizar',
            tabla: 'ctb_bancos',
            registroId: (string) $cuenta->id,
            datosAnteriores: $anteriores,
            datosNuevos: $cuenta->toArray(),
            descripcion: "Cuenta bancaria actualizada: {$cuenta->nombre_banco} {$cuenta->numero_cuenta}"
        );

        return $cuenta->load([
            'banco:id,nombre,abreviatura,codigo_local,codigo_swift,activo',
            'cuentaContable:id,codigo_cuenta,nombre_cuenta,acepta_movimientos',
            'sucursal:id,nombre',
            'moneda:id,codigo,nombre,simbolo',
        ]);
    }

    public function toggleCuentaBancaria(int $id): CtbBanco
    {
        $cuenta = CtbBanco::findOrFail($id);
        $anteriores = $cuenta->toArray();
        $cuenta->estado = $cuenta->estado === 'activa' ? 'inactiva' : 'activa';
        $cuenta->save();

        AuditoriaService::log(
            modulo: 'bancos',
            accion: 'actualizar',
            tabla: 'ctb_bancos',
            registroId: (string) $cuenta->id,
            datosAnteriores: $anteriores,
            datosNuevos: $cuenta->toArray(),
            descripcion: "Estado de cuenta bancaria cambiado a {$cuenta->estado}: {$cuenta->numero_cuenta}"
        );

        return $cuenta;
    }

    public function eliminarCuentaBancaria(int $id): void
    {
        $cuenta = CtbBanco::findOrFail($id);

        $tieneBancoMovs = BancoMovimiento::withTrashed()
            ->where('cuenta_bancaria_id', $cuenta->id)
            ->orWhere('cuenta_destino_id', $cuenta->id)
            ->exists();

        if ($tieneBancoMovs) {
            throw new InvalidArgumentException("No se puede eliminar la cuenta {$cuenta->numero_cuenta} porque tiene movimientos bancarios asociados.");
        }

        $tieneCtbMovsDirectos = CtbMovimiento::where('banco_ctb_id', $cuenta->id)->exists();
        $cuentaContableExclusiva = CtbBanco::where('cuenta_contable_id', $cuenta->cuenta_contable_id)
            ->where('id', '!=', $cuenta->id)
            ->doesntExist();
        $tieneCtbMovsCuenta = $cuentaContableExclusiva
            && CtbMovimiento::where('cuenta_contable_id', $cuenta->cuenta_contable_id)->exists();

        if ($tieneCtbMovsDirectos || $tieneCtbMovsCuenta) {
            throw new InvalidArgumentException("No se puede eliminar la cuenta {$cuenta->numero_cuenta} porque tiene movimientos contables registrados.");
        }

        if (Schema::hasTable('ctb_saldos_bancos') && CtbSaldoBanco::where('cuenta_bancaria_id', $cuenta->id)->exists()) {
            throw new InvalidArgumentException("No se puede eliminar la cuenta {$cuenta->numero_cuenta} porque tiene saldos iniciales mensuales registrados.");
        }

        $anteriores = $cuenta->toArray();
        $cuenta->delete();

        AuditoriaService::log(
            modulo: 'bancos',
            accion: 'eliminar',
            tabla: 'ctb_bancos',
            registroId: (string) $id,
            datosAnteriores: $anteriores,
            descripcion: "Cuenta bancaria eliminada: {$cuenta->nombre_banco} {$cuenta->numero_cuenta}"
        );
    }

    // ==================== 2b. SALDOS INICIALES MENSUALES (ctb_saldos_bancos) ====================

    public function listarSaldosIniciales(?int $cuentaId = null, ?int $anio = null)
    {
        return CtbSaldoBanco::with([
            'cuentaBancaria:id,nombre_banco,numero_cuenta,banco_id,cuenta_contable_id',
            'actualizadoPor:id,name',
        ])
            ->when($cuentaId, fn ($q) => $q->where('cuenta_bancaria_id', $cuentaId))
            ->when($anio, fn ($q) => $q->where('anio', $anio))
            ->orderByDesc('anio')
            ->orderByDesc('mes')
            ->orderBy('cuenta_bancaria_id')
            ->get();
    }

    public function guardarSaldoInicial(array $data, ?int $userId = null): CtbSaldoBanco
    {
        $cuenta = CtbBanco::findOrFail((int) $data['cuenta_bancaria_id']);
        $anio = (int) $data['anio'];
        $mes = (int) $data['mes'];
        $saldo = round((float) $data['saldo_inicial'], 2);

        $registro = CtbSaldoBanco::updateOrCreate(
            [
                'cuenta_bancaria_id' => $cuenta->id,
                'anio' => $anio,
                'mes' => $mes,
            ],
            [
                'saldo_inicial' => $saldo,
                'updated_by' => $userId ?? Auth::id(),
            ]
        );

        AuditoriaService::log(
            modulo: 'bancos',
            accion: 'saldos_iniciales',
            tabla: 'ctb_saldos_bancos',
            registroId: (string) $registro->id,
            datosNuevos: $registro->toArray(),
            descripcion: "Saldo inicial {$mes}/{$anio} cuenta {$cuenta->numero_cuenta}: Q" . number_format($saldo, 2)
        );

        return $registro->load(['cuentaBancaria:id,nombre_banco,numero_cuenta', 'actualizadoPor:id,name']);
    }

    public function actualizarSaldoInicial(int $id, array $data, ?int $userId = null): CtbSaldoBanco
    {
        $registro = CtbSaldoBanco::findOrFail($id);
        $anteriores = $registro->toArray();

        $cuentaId = array_key_exists('cuenta_bancaria_id', $data) ? (int) $data['cuenta_bancaria_id'] : (int) $registro->cuenta_bancaria_id;
        $anio = array_key_exists('anio', $data) ? (int) $data['anio'] : (int) $registro->anio;
        $mes = array_key_exists('mes', $data) ? (int) $data['mes'] : (int) $registro->mes;

        $duplicado = CtbSaldoBanco::where('cuenta_bancaria_id', $cuentaId)
            ->where('anio', $anio)
            ->where('mes', $mes)
            ->where('id', '!=', $registro->id)
            ->exists();
        if ($duplicado) {
            throw new InvalidArgumentException("Ya existe un saldo inicial registrado para {$mes}/{$anio} en esa cuenta bancaria.");
        }

        $registro->update([
            'cuenta_bancaria_id' => $cuentaId,
            'anio' => $anio,
            'mes' => $mes,
            'saldo_inicial' => round((float) $data['saldo_inicial'], 2),
            'updated_by' => $userId ?? Auth::id(),
        ]);

        AuditoriaService::log(
            modulo: 'bancos',
            accion: 'actualizar',
            tabla: 'ctb_saldos_bancos',
            registroId: (string) $registro->id,
            datosAnteriores: $anteriores,
            datosNuevos: $registro->toArray(),
            descripcion: "Saldo inicial {$mes}/{$anio} actualizado: Q" . number_format((float) $registro->saldo_inicial, 2)
        );

        return $registro->load(['cuentaBancaria:id,nombre_banco,numero_cuenta', 'actualizadoPor:id,name']);
    }

    public function eliminarSaldoInicial(int $id): void
    {
        $registro = CtbSaldoBanco::findOrFail($id);
        $anteriores = $registro->toArray();
        $registro->delete();

        AuditoriaService::log(
            modulo: 'bancos',
            accion: 'eliminar',
            tabla: 'ctb_saldos_bancos',
            registroId: (string) $id,
            datosAnteriores: $anteriores,
            descripcion: "Saldo inicial {$registro->mes}/{$registro->anio} eliminado (cuenta ID {$registro->cuenta_bancaria_id})"
        );
    }

    // ==================== 2c. CATÁLOGO DE CHEQUES (banco_catalogo_cheques) ====================

    public function listarCatalogoCheques(?bool $soloActivos = null)
    {
        return BancoCatalogoCheque::withCount('adicionales')
            ->when($soloActivos === true, fn ($q) => $q->where('activo', true))
            ->when($soloActivos === false, fn ($q) => $q->where('activo', false))
            ->orderBy('nombre')
            ->get();
    }

    public function guardarCatalogoCheque(array $data): BancoCatalogoCheque
    {
        $item = BancoCatalogoCheque::create([
            'nombre' => trim($data['nombre']),
            'activo' => array_key_exists('activo', $data) ? (bool) $data['activo'] : true,
        ]);

        AuditoriaService::log(
            modulo: 'bancos',
            accion: 'crear',
            tabla: 'banco_catalogo_cheques',
            registroId: (string) $item->id,
            datosNuevos: $item->toArray(),
            descripcion: "Campo de catálogo de cheques creado: {$item->nombre}"
        );

        return $item;
    }

    public function actualizarCatalogoCheque(int $id, array $data): BancoCatalogoCheque
    {
        $item = BancoCatalogoCheque::findOrFail($id);
        $anteriores = $item->toArray();

        $item->update([
            'nombre' => trim($data['nombre']),
            'activo' => array_key_exists('activo', $data) ? (bool) $data['activo'] : $item->activo,
        ]);

        AuditoriaService::log(
            modulo: 'bancos',
            accion: 'actualizar',
            tabla: 'banco_catalogo_cheques',
            registroId: (string) $item->id,
            datosAnteriores: $anteriores,
            datosNuevos: $item->toArray(),
            descripcion: "Campo de catálogo de cheques actualizado: {$item->nombre}"
        );

        return $item;
    }

    public function eliminarCatalogoCheque(int $id): void
    {
        $item = BancoCatalogoCheque::findOrFail($id);

        if (BancoChequeAdicional::where('catalogo_id', $item->id)->exists()) {
            throw new InvalidArgumentException("No se puede eliminar \"{$item->nombre}\" porque ya tiene valores registrados en cheques.");
        }

        $anteriores = $item->toArray();
        $item->delete();

        AuditoriaService::log(
            modulo: 'bancos',
            accion: 'eliminar',
            tabla: 'banco_catalogo_cheques',
            registroId: (string) $id,
            datosAnteriores: $anteriores,
            descripcion: "Campo de catálogo de cheques eliminado: {$item->nombre}"
        );
    }

    // ==================== 3. MOVIMIENTOS BANCARIOS Y CHEQUES VOUCHER ====================

    public function siguienteNumeroCheque(int $cuentaBancariaId, ?int $excluirMovimientoId = null): int
    {
        $cuenta = CtbBanco::findOrFail($cuentaBancariaId);

        $numeros = BancoMovimiento::where('cuenta_bancaria_id', $cuenta->id)
            ->where('tipo', 'CHEQUE')
            ->when($excluirMovimientoId, fn ($q) => $q->where('id', '!=', $excluirMovimientoId))
            ->pluck('numero_documento');

        $max = 0;
        foreach ($numeros as $num) {
            $limpio = trim((string) $num);
            if ($limpio !== '' && ctype_digit($limpio)) {
                $val = (int) $limpio;
                if ($val > $max) {
                    $max = $val;
                }
            }
        }

        if ($max > 0) {
            return $max + 1;
        }

        return max(1, (int) ($cuenta->correlativo_cheque_actual ?: 1));
    }

    /**
     * Validación estricta del payload de cheque (y compatible con depósitos/ND multi-línea).
     * Permite retenciones ISR/IVA validando `monto <= totalDebe` (NO exige `monto == totalDebe`).
     *
     * @return array{
     *   numero_documento: string,
     *   fecha: string,
     *   fecha_contable: string,
     *   beneficiario: string|null,
     *   concepto: string,
     *   cantidad_letras: string,
     *   monto: float,
     *   lineas_detalle: array<int, array<string, mixed>>,
     *   lineas_poliza: array<int, array<string, mixed>>,
     *   modo_poliza_completa: bool
     * }
     */
    public function validarChequePayload(
        array $data,
        CtbBanco $cuenta,
        ?BancoMovimiento $existente = null
    ): array {
        $fecha = trim((string) ($data['fecha'] ?? ($existente?->fecha?->toDateString() ?? '')));
        if ($fecha === '') {
            throw new InvalidArgumentException('La fecha del documento es obligatoria.');
        }

        $fechaContable = trim((string) ($data['fecha_contable'] ?? ($existente?->fecha_contable?->toDateString() ?? $fecha)));
        if ($fechaContable === '') {
            $fechaContable = $fecha;
        }

        $this->periodoService->asegurarPeriodoAbierto($fechaContable, $cuenta->sucursal_id);

        $numDoc = trim((string) ($data['numero_documento'] ?? ($existente?->numero_documento ?? '')));
        if ($numDoc === '' || strtoupper($numDoc) === 'X') {
            throw new InvalidArgumentException('El número de cheque/documento es obligatorio y no puede ser "X".');
        }

        $monto = round((float) ($data['monto'] ?? ($existente?->monto ?? 0)), 2);
        if ($monto <= 0) {
            throw new InvalidArgumentException('El monto del cheque debe ser mayor a Q0.00.');
        }

        $conceptoRaw = trim((string) ($data['concepto'] ?? ($existente?->concepto ?? '')));
        if ($conceptoRaw === '') {
            throw new InvalidArgumentException('La glosa / concepto es obligatoria.');
        }

        $beneficiarioRaw = trim((string) ($data['beneficiario'] ?? ($existente?->beneficiario ?? '')));
        if ($beneficiarioRaw === '') {
            throw new InvalidArgumentException('El beneficiario ("Páguese a la orden de") es obligatorio.');
        }

        $duplicado = BancoMovimiento::where('cuenta_bancaria_id', $cuenta->id)
            ->where('tipo', 'CHEQUE')
            ->where('numero_documento', $numDoc)
            ->when($existente, fn ($q) => $q->where('id', '!=', $existente->id))
            ->exists();
        if ($duplicado) {
            throw new InvalidArgumentException("El cheque No. {$numDoc} ya existe en esta cuenta bancaria.");
        }

        $beneficiario = mb_strtoupper($beneficiarioRaw, 'UTF-8');
        $concepto = mb_strtoupper($conceptoRaw, 'UTF-8');
        $cantidadLetras = $this->numeroALetras->convertir($monto);

        $detalles = $data['detalles'] ?? [];
        $lineasDetalle = [];
        $lineasPoliza = [];
        $modoPolizaCompleta = false;

        if (!empty($detalles)) {
            $sumDebe = 0.0;
            $sumHaber = 0.0;
            $tieneCuentaBancoHaber = false;

            foreach ($detalles as $idx => $d) {
                $cuentaLineaId = (int) ($d['cuenta_contable_id'] ?? 0);
                if ($cuentaLineaId <= 0) {
                    throw new InvalidArgumentException('Todas las líneas contables requieren una cuenta de detalle.');
                }
                $this->validarCuentaDetalle($cuentaLineaId);

                $debe = round((float) ($d['debe'] ?? 0), 2);
                $haber = round((float) ($d['haber'] ?? 0), 2);

                if ($debe > 0 && $haber > 0) {
                    throw new InvalidArgumentException('Una línea contable no puede tener monto en DEBE y HABER simultáneamente.');
                }
                if ($debe <= 0 && $haber <= 0) {
                    throw new InvalidArgumentException('Cada línea contable debe tener un monto mayor a 0 en DEBE o HABER.');
                }

                $sumDebe += $debe;
                $sumHaber += $haber;

                if ($cuentaLineaId === (int) $cuenta->cuenta_contable_id && $haber > 0) {
                    $tieneCuentaBancoHaber = true;
                }

                $desc = trim((string) ($d['descripcion'] ?? '')) !== ''
                    ? trim((string) $d['descripcion'])
                    : $concepto;

                $lineasDetalle[] = [
                    'cuenta_contable_id' => $cuentaLineaId,
                    'fuente_fondo_id' => !empty($d['fuente_fondo_id']) ? (int) $d['fuente_fondo_id'] : (!empty($data['fuente_fondo_id']) ? (int) $data['fuente_fondo_id'] : null),
                    'descripcion' => $desc,
                    'debe' => $debe,
                    'haber' => $haber,
                    'es_depreciable' => (bool) ($d['es_depreciable'] ?? false),
                    'af_categoria_id' => !empty($d['af_categoria_id']) ? (int) $d['af_categoria_id'] : null,
                ];
            }

            $sumDebe = round($sumDebe, 2);
            $sumHaber = round($sumHaber, 2);

            if ($sumDebe <= 0) {
                throw new InvalidArgumentException('El total del DEBE debe ser mayor a Q0.00.');
            }

            // Regla clave de retenciones: el monto del cheque NO puede superar el total del DEBE
            if ($monto > $sumDebe + 0.001) {
                throw new InvalidArgumentException(
                    sprintf(
                        'El monto del cheque (Q%s) no puede ser mayor que el total del DEBE (Q%s).',
                        number_format($monto, 2, '.', ''),
                        number_format($sumDebe, 2, '.', '')
                    )
                );
            }

            // Detectar si el payload ya trae la póliza completa (con la línea del banco al HABER y cuadrada)
            if (count($lineasDetalle) >= 2 && $tieneCuentaBancoHaber && abs($sumDebe - $sumHaber) <= 0.001) {
                $modoPolizaCompleta = true;
                foreach ($lineasDetalle as $ld) {
                    $lineasPoliza[] = [
                        'cuenta_contable_id' => $ld['cuenta_contable_id'],
                        'fuente_fondo_id' => $ld['fuente_fondo_id'],
                        'debe' => $ld['debe'],
                        'haber' => $ld['haber'],
                        'detalle' => $ld['descripcion'],
                        'proveedor_id' => $data['proveedor_id'] ?? null,
                        'banco_ctb_id' => $ld['cuenta_contable_id'] === (int) $cuenta->cuenta_contable_id ? $cuenta->id : null,
                    ];
                }
            } else {
                // Modo contrapartida automática (soporta retenciones: Debe 1000, Haber Retención 50, Cheque 950)
                if (abs(($sumDebe - $sumHaber) - $monto) > 0.009) {
                    throw new InvalidArgumentException(
                        sprintf(
                            'La póliza no cuadra: Debe Q%s - Haber Q%s = Q%s no coincide con el monto del cheque (Q%s).',
                            number_format($sumDebe, 2, '.', ''),
                            number_format($sumHaber, 2, '.', ''),
                            number_format($sumDebe - $sumHaber, 2, '.', ''),
                            number_format($monto, 2, '.', '')
                        )
                    );
                }

                foreach ($lineasDetalle as $ld) {
                    $lineasPoliza[] = [
                        'cuenta_contable_id' => $ld['cuenta_contable_id'],
                        'fuente_fondo_id' => $ld['fuente_fondo_id'],
                        'debe' => $ld['debe'],
                        'haber' => $ld['haber'],
                        'detalle' => $ld['descripcion'],
                        'proveedor_id' => $data['proveedor_id'] ?? null,
                        'banco_ctb_id' => null,
                    ];
                }

                $lineasPoliza[] = [
                    'cuenta_contable_id' => (int) $cuenta->cuenta_contable_id,
                    'fuente_fondo_id' => !empty($data['fuente_fondo_id']) ? (int) $data['fuente_fondo_id'] : null,
                    'debe' => 0.00,
                    'haber' => $monto,
                    'detalle' => "CHEQUE #{$numDoc} — {$concepto}",
                    'proveedor_id' => $data['proveedor_id'] ?? null,
                    'banco_ctb_id' => $cuenta->id,
                ];
            }
        } else {
            // Sin líneas explícitas: generar contrapartida automática de gasto + línea HABER al banco
            $contrapartidaId = !empty($data['cuenta_contrapartida_id'])
                ? $this->validarCuentaDetalle((int) $data['cuenta_contrapartida_id'])->id
                : $this->resolverCuentaContrapartidaDefault('gasto', (int) $cuenta->cuenta_contable_id);

            $lineasPoliza[] = [
                'cuenta_contable_id' => $contrapartidaId,
                'fuente_fondo_id' => !empty($data['fuente_fondo_id']) ? (int) $data['fuente_fondo_id'] : null,
                'debe' => $monto,
                'haber' => 0.00,
                'detalle' => $concepto,
                'proveedor_id' => $data['proveedor_id'] ?? null,
                'banco_ctb_id' => null,
            ];
            $lineasPoliza[] = [
                'cuenta_contable_id' => (int) $cuenta->cuenta_contable_id,
                'fuente_fondo_id' => !empty($data['fuente_fondo_id']) ? (int) $data['fuente_fondo_id'] : null,
                'debe' => 0.00,
                'haber' => $monto,
                'detalle' => "CHEQUE #{$numDoc} — {$concepto}",
                'proveedor_id' => $data['proveedor_id'] ?? null,
                'banco_ctb_id' => $cuenta->id,
            ];
        }

        if (count($lineasPoliza) < 2) {
            throw new InvalidArgumentException('La póliza del cheque requiere al menos 2 líneas contables.');
        }

        return [
            'numero_documento' => $numDoc,
            'fecha' => $fecha,
            'fecha_contable' => $fechaContable,
            'beneficiario' => $beneficiario,
            'concepto' => $concepto,
            'cantidad_letras' => $cantidadLetras,
            'monto' => $monto,
            'lineas_detalle' => $lineasDetalle,
            'lineas_poliza' => $lineasPoliza,
            'modo_poliza_completa' => $modoPolizaCompleta,
        ];
    }

    public function obtenerMovimiento(int $id, ?User $user = null): array
    {
        $mov = BancoMovimiento::with([
            'detalles.cuentaContable:id,codigo_cuenta,nombre_cuenta',
            'adicionales.catalogo:id,nombre,activo',
            'cuentaBancaria.banco:id,nombre,abreviatura',
            'cuentaBancaria.moneda:id,codigo,nombre,simbolo',
            'diario.movimientos.cuentaContable:id,codigo_cuenta,nombre_cuenta',
            'usuario:id,name',
            'usuarioAsignado:id,name,sucursal_id',
            'fuenteFondo:id,codigo,nombre',
        ])->findOrFail($id);

        $asignacionPorUsuario = $this->permisoAsignacion->asignacionPorUsuario($mov);
        if ($mov->diario) {
            $asignacionPorUsuario = $asignacionPorUsuario || $this->permisoAsignacion->asignacionPorUsuario($mov->diario);
        }

        return [
            'movimiento' => $mov,
            'asignacion_por_usuario' => $asignacionPorUsuario,
            'puede_reimprimir' => $this->permisoAsignacion->puedeReimprimirCheques($user),
            'nivel_asignacion' => $this->permisoAsignacion->nivelAsignacion(
                $user,
                $mov->tipo === 'CHEQUE' ? 'cheques' : 'transferencias'
            ),
        ];
    }

    public function registrarMovimiento(array $data, ?int $userId = null): array
    {
        $user = Auth::user();
        $userId = $userId ?? $user?->id;

        // Idempotencia para evitar doble emisión de cheque/movimiento
        if (!empty($data['idempotency_key'])) {
            $existente = BancoMovimiento::with('detalles.cuentaContable', 'adicionales.catalogo', 'cuentaBancaria', 'diario')
                ->where('idempotency_key', $data['idempotency_key'])
                ->first();
            if ($existente) {
                return ['movimiento' => $existente, 'idempotente' => true];
            }
        }

        $cuenta = CtbBanco::with('cuentaContable')->findOrFail((int) $data['cuenta_bancaria_id']);
        if ($cuenta->estado !== 'activa') {
            throw new InvalidArgumentException('La cuenta bancaria seleccionada no está activa.');
        }

        $chequeValidado = null;
        $noChequeValidado = null;
        $asignacion = [
            'sucursal_id' => (int) ($data['sucursal_id'] ?? $cuenta->sucursal_id),
            'usuario_asignado_id' => $userId,
            'tipo_asignacion' => $data['tipo_asignacion'] ?? 'byUser',
            'nivel' => 0,
        ];

        if ($data['tipo'] === 'CHEQUE') {
            $chequeValidado = $this->validarChequePayload($data, $cuenta);
            $asignacion = $this->permisoAsignacion->resolverAgencia($user, $data, 'cheques', (int) $cuenta->sucursal_id);
        } else {
            $noChequeValidado = $this->validarMovimientoNoChequePayload($data, $cuenta);
            $asignacion = $user
                ? $this->permisoAsignacion->resolverAgencia($user, $data, 'transferencias', (int) $cuenta->sucursal_id)
                : [
                    'sucursal_id' => (int) ($data['sucursal_id'] ?? $cuenta->sucursal_id),
                    'usuario_asignado_id' => $userId,
                    'tipo_asignacion' => $data['tipo_asignacion'] ?? 'byUser',
                    'nivel' => 0,
                ];
        }

        $monto = $chequeValidado ? $chequeValidado['monto'] : $noChequeValidado['monto'];
        $esSalida = $chequeValidado ? true : $noChequeValidado['es_salida'];

        $movimiento = DB::transaction(function () use ($data, $cuenta, $monto, $esSalida, $userId, $chequeValidado, $noChequeValidado, $asignacion) {
            // Bloquear cuenta bancaria dentro de la transacción para proteger saldo y correlativo de cheque
            $cuenta = CtbBanco::with('cuentaContable')
                ->whereKey($cuenta->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($data['tipo'] === 'CHEQUE' && $chequeValidado) {
                $dupCheque = BancoMovimiento::where('cuenta_bancaria_id', $cuenta->id)
                    ->where('tipo', 'CHEQUE')
                    ->where('numero_documento', $chequeValidado['numero_documento'])
                    ->exists();
                if ($dupCheque) {
                    throw new InvalidArgumentException("El cheque No. {$chequeValidado['numero_documento']} ya existe en la cuenta {$cuenta->numero_cuenta}.");
                }
            }

            $cajaMovId = null;
            $bovedaMovId = null;
            $origenFondos = $data['origen_fondos'] ?? null;

            // Integración Caja / Bóveda para depósitos bancarios
            if ($data['tipo'] === 'DEPOSITO' && $origenFondos === 'CAJA' && Schema::hasTable('movimiento_cajas')) {
                $caja = CajaService::getCajaAbierta($userId, $cuenta->sucursal_id);
                if (!$caja) {
                    throw new InvalidArgumentException('No hay una caja abierta en la sucursal para registrar el depósito desde Caja.');
                }
                $cajaMov = MovimientoCaja::create([
                    'caja_id' => $caja->id,
                    'tipo' => 'decremento',
                    'monto' => $monto,
                    'concepto' => "Depósito bancario {$cuenta->nombre_banco} #{$noChequeValidado['numero_documento']}: {$noChequeValidado['concepto']}",
                    'estado' => 'aplicado',
                    'user_id' => $userId,
                ]);
                $cajaMovId = $cajaMov->id;
            } elseif ($data['tipo'] === 'DEPOSITO' && $origenFondos === 'BOVEDA' && Schema::hasTable('boveda_movimientos')) {
                $bovedaId = $data['boveda_id'] ?? Boveda::where('sucursal_id', $cuenta->sucursal_id)->value('id') ?? Boveda::query()->value('id');
                if (!$bovedaId) {
                    throw new InvalidArgumentException('No se encontró una bóveda activa para vincular el depósito.');
                }
                $bovMov = BovedaMovimiento::create([
                    'boveda_id' => (int) $bovedaId,
                    'usuario_id' => $userId,
                    'sucursal_id' => $cuenta->sucursal_id,
                    'tipo_movimiento' => 'salida',
                    'monto' => $monto,
                    'concepto' => "Depósito bancario {$cuenta->nombre_banco} #{$noChequeValidado['numero_documento']}: {$noChequeValidado['concepto']}",
                    'referencia' => $noChequeValidado['numero_documento'],
                    'estado' => 'pendiente',
                ]);
                $bovedaMovId = $bovMov->id;
            }

            $mov = BancoMovimiento::create([
                'cuenta_bancaria_id' => $cuenta->id,
                'sucursal_id' => $asignacion['sucursal_id'],
                'tipo' => $data['tipo'],
                'numero_documento' => $chequeValidado ? $chequeValidado['numero_documento'] : $noChequeValidado['numero_documento'],
                'fecha' => $chequeValidado ? $chequeValidado['fecha'] : $noChequeValidado['fecha'],
                'fecha_contable' => $chequeValidado ? $chequeValidado['fecha_contable'] : $noChequeValidado['fecha_contable'],
                'fecha_bancaria' => $data['fecha_bancaria'] ?? ($chequeValidado ? $chequeValidado['fecha'] : $noChequeValidado['fecha']),
                'beneficiario' => $chequeValidado ? $chequeValidado['beneficiario'] : $noChequeValidado['beneficiario'],
                'destino' => $chequeValidado
                    ? (!empty($data['destino']) ? trim((string) $data['destino']) : null)
                    : $noChequeValidado['destino'],
                'proveedor_id' => $data['proveedor_id'] ?? null,
                'concepto' => $chequeValidado ? $chequeValidado['concepto'] : $noChequeValidado['concepto'],
                'cantidad_letras' => $chequeValidado ? $chequeValidado['cantidad_letras'] : $noChequeValidado['cantidad_letras'],
                'negociable' => array_key_exists('negociable', $data) ? (bool) $data['negociable'] : true,
                'monto' => $monto,
                'estado' => 'EMITIDO',
                'emitido' => 0,
                'conciliado' => false,
                'cuenta_destino_id' => $chequeValidado ? ($data['cuenta_destino_id'] ?? null) : ($noChequeValidado['cuenta_destino']?->id),
                'origen_fondos' => $origenFondos,
                'fuente_fondo_id' => !empty($data['fuente_fondo_id']) ? (int) $data['fuente_fondo_id'] : null,
                'caja_movimiento_id' => $cajaMovId,
                'boveda_movimiento_id' => $bovedaMovId,
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'usuario_id' => $userId,
                'usuario_asignado_id' => $asignacion['usuario_asignado_id'],
                'tipo_asignacion' => $asignacion['tipo_asignacion'],
            ]);

            if ($data['tipo'] === 'CHEQUE' && $chequeValidado) {
                foreach ($chequeValidado['lineas_detalle'] as $ld) {
                    $detRow = BancoMovimientoDetalle::create([
                        'banco_movimiento_id' => $mov->id,
                        'cuenta_contable_id' => $ld['cuenta_contable_id'],
                        'descripcion' => $ld['descripcion'],
                        'debe' => $ld['debe'],
                        'haber' => $ld['haber'],
                        'es_depreciable' => $ld['es_depreciable'],
                        'af_categoria_id' => $ld['af_categoria_id'],
                    ]);

                    $this->enviarABandejaDepreciableSiAplica(
                        $detRow,
                        $mov,
                        (int) $asignacion['sucursal_id'],
                        $data['proveedor_id'] ?? null
                    );
                }

                $this->sincronizarAdicionalesCheque($mov, $data['adicionales'] ?? []);

                $diario = $this->crearPolizaBancaria(
                    tipoCodigo: TiposPolizaBancaria::CHEQUE,
                    tipoOrigen: 'gasto',
                    fecha: $chequeValidado['fecha'],
                    numeroDocumento: $mov->numero_documento,
                    glosa: "CHEQUE #{$mov->numero_documento} ({$cuenta->nombre_banco}) — {$mov->concepto}",
                    sucursalId: (int) $asignacion['sucursal_id'],
                    monedaId: (int) $cuenta->moneda_id,
                    lineas: $chequeValidado['lineas_poliza'],
                    userId: $userId,
                    fechaContable: $chequeValidado['fecha_contable'],
                    codAux: TiposPolizaBancaria::COD_AUX_CHEQUES,
                    docBanco: $mov->numero_documento,
                    usuarioAsignadoId: $asignacion['usuario_asignado_id'],
                    fuenteFondoId: $mov->fuente_fondo_id
                );

                $mov->diario_id = $diario->id;
                $mov->save();
            } else {
                foreach ($noChequeValidado['lineas_detalle'] as $ld) {
                    $detRow = BancoMovimientoDetalle::create([
                        'banco_movimiento_id' => $mov->id,
                        'cuenta_contable_id' => $ld['cuenta_contable_id'],
                        'descripcion' => $ld['descripcion'],
                        'debe' => $ld['debe'],
                        'haber' => $ld['haber'],
                        'es_depreciable' => $ld['es_depreciable'],
                        'af_categoria_id' => $ld['af_categoria_id'],
                    ]);

                    $this->enviarABandejaDepreciableSiAplica(
                        $detRow,
                        $mov,
                        (int) $asignacion['sucursal_id'],
                        $data['proveedor_id'] ?? null
                    );
                }

                $dest = $noChequeValidado['cuenta_destino'];
                $glosa = $data['tipo'] === 'TRANSFERENCIA_SALIDA' && $dest
                    ? "Transferencia interna {$cuenta->nombre_banco} → {$dest->nombre_banco} #{$mov->numero_documento}"
                    : "{$mov->tipo} #{$mov->numero_documento} ({$cuenta->nombre_banco}) — {$mov->concepto}";

                $tipoOrigen = match ($data['tipo']) {
                    'DEPOSITO' => 'caja',
                    'NOTA_CREDITO' => 'otro',
                    default => 'ajuste',
                };

                $diario = $this->crearPolizaBancaria(
                    tipoCodigo: $noChequeValidado['tipo_poliza_codigo'],
                    tipoOrigen: $tipoOrigen,
                    fecha: $noChequeValidado['fecha'],
                    numeroDocumento: $mov->numero_documento,
                    glosa: $glosa,
                    sucursalId: (int) $asignacion['sucursal_id'],
                    monedaId: (int) $cuenta->moneda_id,
                    lineas: $noChequeValidado['lineas_poliza'],
                    userId: $userId,
                    fechaContable: $noChequeValidado['fecha_contable'],
                    codAux: TiposPolizaBancaria::COD_AUX_DEPOSITOS,
                    docBanco: $mov->numero_documento,
                    usuarioAsignadoId: $asignacion['usuario_asignado_id'],
                    fuenteFondoId: $mov->fuente_fondo_id
                );

                $mov->diario_id = $diario->id;
                $mov->save();

                if ($data['tipo'] === 'TRANSFERENCIA_SALIDA' && $dest) {
                    BancoMovimiento::create([
                        'cuenta_bancaria_id' => $dest->id,
                        'sucursal_id' => $dest->sucursal_id,
                        'tipo' => 'TRANSFERENCIA_ENTRADA',
                        'numero_documento' => $mov->numero_documento,
                        'fecha' => $mov->fecha,
                        'fecha_contable' => $mov->fecha_contable,
                        'fecha_bancaria' => $mov->fecha_bancaria,
                        'beneficiario' => $dest->nombre_banco,
                        'destino' => $mov->destino,
                        'concepto' => "Transferencia recibida de {$cuenta->nombre_banco} — {$mov->concepto}",
                        'cantidad_letras' => $mov->cantidad_letras,
                        'negociable' => true,
                        'monto' => $monto,
                        'estado' => 'EMITIDO',
                        'emitido' => 0,
                        'conciliado' => false,
                        'diario_id' => $diario->id,
                        'cuenta_destino_id' => $cuenta->id,
                        'usuario_id' => $userId,
                        'usuario_asignado_id' => $asignacion['usuario_asignado_id'],
                        'tipo_asignacion' => $asignacion['tipo_asignacion'],
                        'fuente_fondo_id' => $mov->fuente_fondo_id,
                    ]);

                    $dest->saldo_actual = round((float) $dest->saldo_actual + $monto, 2);
                    $dest->save();
                }
            }

            // Actualizar saldo y correlativo de cheques
            $cuenta->saldo_actual = $esSalida
                ? round((float) $cuenta->saldo_actual - $monto, 2)
                : round((float) $cuenta->saldo_actual + $monto, 2);

            if ($mov->tipo === 'CHEQUE' && is_numeric($mov->numero_documento)) {
                $siguiente = ((int) $mov->numero_documento) + 1;
                if ($siguiente > (int) $cuenta->correlativo_cheque_actual) {
                    $cuenta->correlativo_cheque_actual = $siguiente;
                }
            }
            $cuenta->save();

            AuditoriaService::log(
                modulo: 'bancos',
                accion: 'crear',
                tabla: 'banco_movimientos',
                registroId: (string) $mov->id,
                datosNuevos: $mov->toArray(),
                descripcion: "Movimiento {$mov->tipo} #{$mov->numero_documento} por Q" . number_format($monto, 2)
            );

            return $mov->fresh(['detalles.cuentaContable', 'adicionales.catalogo', 'cuentaBancaria', 'diario']);
        });

        return ['movimiento' => $movimiento, 'idempotente' => false];
    }

    public function actualizarCheque(int $id, array $data, ?User $user = null): BancoMovimiento
    {
        $user = $user ?? Auth::user();
        $mov = BancoMovimiento::findOrFail($id);

        if ($mov->tipo !== 'CHEQUE') {
            throw new InvalidArgumentException('Esta acción aplica únicamente a cheques emitidos.');
        }

        if ($mov->emitido === 2 || $mov->estado === 'ANULADO') {
            throw new InvalidArgumentException('No se puede editar un cheque que ya ha sido ANULADO.');
        }

        $fechaOriginal = $mov->fecha_contable?->toDateString() ?? $mov->fecha?->toDateString() ?? now()->toDateString();
        $this->periodoService->asegurarPeriodoAbierto($fechaOriginal, $mov->sucursal_id);

        $cuentaAnterior = CtbBanco::findOrFail($mov->cuenta_bancaria_id);
        $cuentaNueva = !empty($data['cuenta_bancaria_id'])
            ? CtbBanco::with('cuentaContable')->findOrFail((int) $data['cuenta_bancaria_id'])
            : CtbBanco::with('cuentaContable')->findOrFail($mov->cuenta_bancaria_id);

        if ($cuentaNueva->estado !== 'activa') {
            throw new InvalidArgumentException('La cuenta bancaria seleccionada no está activa.');
        }

        $validado = $this->validarChequePayload($data, $cuentaNueva, $mov);
        $asignacion = $this->permisoAsignacion->resolverAgencia($user, $data, 'cheques', (int) $cuentaNueva->sucursal_id);

        return DB::transaction(function () use ($mov, $data, $cuentaAnterior, $cuentaNueva, $validado, $asignacion, $user) {
            $mov = BancoMovimiento::whereKey($mov->id)->lockForUpdate()->firstOrFail();
            if ($mov->emitido === 2 || $mov->estado === 'ANULADO') {
                throw new InvalidArgumentException('No se puede editar un cheque que ya ha sido ANULADO.');
            }

            if ($cuentaAnterior->id === $cuentaNueva->id) {
                $cuentaAnterior = CtbBanco::whereKey($cuentaAnterior->id)->lockForUpdate()->firstOrFail();
                $cuentaNueva = $cuentaAnterior;
            } elseif ($cuentaAnterior->id < $cuentaNueva->id) {
                $cuentaAnterior = CtbBanco::whereKey($cuentaAnterior->id)->lockForUpdate()->firstOrFail();
                $cuentaNueva = CtbBanco::with('cuentaContable')->whereKey($cuentaNueva->id)->lockForUpdate()->firstOrFail();
            } else {
                $cuentaNueva = CtbBanco::with('cuentaContable')->whereKey($cuentaNueva->id)->lockForUpdate()->firstOrFail();
                $cuentaAnterior = CtbBanco::whereKey($cuentaAnterior->id)->lockForUpdate()->firstOrFail();
            }

            $anteriores = $mov->toArray();
            $montoAnterior = (float) $mov->monto;

            // Revertir efecto anterior y aplicar nuevo saldo
            $cuentaAnterior->saldo_actual = round((float) $cuentaAnterior->saldo_actual + $montoAnterior, 2);
            $cuentaAnterior->save();

            $cuentaNueva->refresh();
            $cuentaNueva->saldo_actual = round((float) $cuentaNueva->saldo_actual - $validado['monto'], 2);
            if (is_numeric($validado['numero_documento'])) {
                $sig = ((int) $validado['numero_documento']) + 1;
                if ($sig > (int) $cuentaNueva->correlativo_cheque_actual) {
                    $cuentaNueva->correlativo_cheque_actual = $sig;
                }
            }
            $cuentaNueva->save();

            $mov->update([
                'cuenta_bancaria_id' => $cuentaNueva->id,
                'sucursal_id' => $asignacion['sucursal_id'],
                'numero_documento' => $validado['numero_documento'],
                'fecha' => $validado['fecha'],
                'fecha_contable' => $validado['fecha_contable'],
                'fecha_bancaria' => $data['fecha_bancaria'] ?? $validado['fecha'],
                'beneficiario' => $validado['beneficiario'],
                'proveedor_id' => array_key_exists('proveedor_id', $data) ? $data['proveedor_id'] : $mov->proveedor_id,
                'concepto' => $validado['concepto'],
                'cantidad_letras' => $validado['cantidad_letras'],
                'negociable' => array_key_exists('negociable', $data) ? (bool) $data['negociable'] : $mov->negociable,
                'monto' => $validado['monto'],
                'fuente_fondo_id' => array_key_exists('fuente_fondo_id', $data) ? $data['fuente_fondo_id'] : $mov->fuente_fondo_id,
                'usuario_asignado_id' => $asignacion['usuario_asignado_id'],
                'tipo_asignacion' => $asignacion['tipo_asignacion'],
            ]);

            // Reemplazar detalles y descartar pendientes AF previos
            BancoMovimientoDetalle::where('banco_movimiento_id', $mov->id)->delete();
            if (Schema::hasTable('af_bandeja_pendientes')) {
                DB::table('af_bandeja_pendientes')
                    ->where('origen_modulo', 'BANCOS')
                    ->where('origen_id', $mov->id)
                    ->where('estado', 'PENDIENTE')
                    ->update(['estado' => 'DESCARTADO', 'updated_at' => now()]);
            }

            foreach ($validado['lineas_detalle'] as $ld) {
                $detRow = BancoMovimientoDetalle::create([
                    'banco_movimiento_id' => $mov->id,
                    'cuenta_contable_id' => $ld['cuenta_contable_id'],
                    'descripcion' => $ld['descripcion'],
                    'debe' => $ld['debe'],
                    'haber' => $ld['haber'],
                    'es_depreciable' => $ld['es_depreciable'],
                    'af_categoria_id' => $ld['af_categoria_id'],
                ]);

                $this->enviarABandejaDepreciableSiAplica(
                    $detRow,
                    $mov,
                    (int) $asignacion['sucursal_id'],
                    $mov->proveedor_id
                );
            }

            if (array_key_exists('adicionales', $data)) {
                $this->sincronizarAdicionalesCheque($mov, $data['adicionales'] ?? []);
            }

            // Reemplazar movimientos en póliza contable existente
            if ($mov->diario_id) {
                $diario = CtbDiario::find($mov->diario_id);
                if ($diario) {
                    $diario->update([
                        'numero_documento' => mb_substr($mov->numero_documento, 0, 50),
                        'doc_banco' => mb_substr($mov->numero_documento, 0, 60),
                        'glosa' => "CHEQUE #{$mov->numero_documento} ({$cuentaNueva->nombre_banco}) — {$mov->concepto}",
                        'fecha_documento' => $validado['fecha'],
                        'fecha_contabilizacion' => $validado['fecha_contable'],
                        'sucursal_id' => $asignacion['sucursal_id'],
                        'centro_costo_sucursal_id' => $asignacion['sucursal_id'],
                        'usuario_asignado_id' => $asignacion['usuario_asignado_id'],
                        'fuente_fondo_id' => $mov->fuente_fondo_id,
                    ]);

                    $this->sincronizarMovimientosDiarioAuditado($diario, $validado['lineas_poliza'], (string) $mov->concepto);
                }
            }

            AuditoriaService::log(
                modulo: 'bancos',
                accion: 'actualizar',
                tabla: 'banco_movimientos',
                registroId: (string) $mov->id,
                datosAnteriores: $anteriores,
                datosNuevos: $mov->toArray(),
                descripcion: "Cheque #{$mov->numero_documento} actualizado (Q" . number_format($validado['monto'], 2) . ")"
            );

            return $mov->fresh(['detalles.cuentaContable', 'adicionales.catalogo', 'cuentaBancaria', 'diario.movimientos']);
        });
    }

    public function imprimirCheque(int $id, ?User $user = null): BancoMovimiento
    {
        $user = $user ?? Auth::user();
        $mov = BancoMovimiento::findOrFail($id);

        if ($mov->tipo !== 'CHEQUE') {
            throw new InvalidArgumentException('Solo los cheques manejan control de impresión y reimpresión.');
        }

        if ($mov->emitido === 2 || $mov->estado === 'ANULADO') {
            throw new InvalidArgumentException('No se puede imprimir un cheque que se encuentra ANULADO.');
        }

        if ($mov->emitido === 1) {
            if (!$this->permisoAsignacion->puedeReimprimirCheques($user)) {
                throw new AuthorizationException('No tienes permiso para reimprimir cheques ya emitidos (bancos.reimprimir_cheque).');
            }
            $mov->impreso_en = now();
            $mov->impreso_por = $user?->id;
            $mov->save();

            AuditoriaService::log(
                modulo: 'bancos',
                accion: 'reimprimir_cheque',
                tabla: 'banco_movimientos',
                registroId: (string) $mov->id,
                descripcion: "Cheque #{$mov->numero_documento} reimpreso por usuario ID {$user?->id}"
            );

            return $mov;
        }

        $mov->emitido = 1;
        $mov->impreso_en = now();
        $mov->impreso_por = $user?->id;
        $mov->save();

        AuditoriaService::log(
            modulo: 'bancos',
            accion: 'imprimir_cheque',
            tabla: 'banco_movimientos',
            registroId: (string) $mov->id,
            descripcion: "Cheque #{$mov->numero_documento} impreso (emitido = 1)"
        );

        return $mov;
    }

    public function actualizarMovimientoNoCheque(int $id, array $data, ?User $user = null): BancoMovimiento
    {
        $user = $user ?? Auth::user();
        $mov = BancoMovimiento::findOrFail($id);

        if ($mov->tipo === 'CHEQUE') {
            return $this->actualizarCheque($id, $data, $user);
        }

        if ($mov->tipo === 'TRANSFERENCIA_ENTRADA') {
            throw new InvalidArgumentException('Las transferencias de entrada se administran desde el movimiento de salida origen.');
        }

        if ($mov->estado === 'ANULADO') {
            throw new InvalidArgumentException('No se puede editar un movimiento que ya fue ANULADO.');
        }

        $fechaOriginal = $mov->fecha_contable?->toDateString() ?? $mov->fecha?->toDateString() ?? now()->toDateString();
        $this->periodoService->asegurarPeriodoAbierto($fechaOriginal, $mov->sucursal_id);

        $cuentaAnterior = CtbBanco::findOrFail($mov->cuenta_bancaria_id);
        $cuentaNueva = !empty($data['cuenta_bancaria_id'])
            ? CtbBanco::with('cuentaContable')->findOrFail((int) $data['cuenta_bancaria_id'])
            : CtbBanco::with('cuentaContable')->findOrFail($mov->cuenta_bancaria_id);

        if ($cuentaNueva->estado !== 'activa') {
            throw new InvalidArgumentException('La cuenta bancaria seleccionada no está activa.');
        }

        $validado = $this->validarMovimientoNoChequePayload($data, $cuentaNueva, $mov);
        $asignacion = $user
            ? $this->permisoAsignacion->resolverAgencia($user, $data, 'transferencias', (int) $cuentaNueva->sucursal_id)
            : [
                'sucursal_id' => (int) ($data['sucursal_id'] ?? $cuentaNueva->sucursal_id),
                'usuario_asignado_id' => $mov->usuario_asignado_id,
                'tipo_asignacion' => $data['tipo_asignacion'] ?? ($mov->tipo_asignacion ?: 'byUser'),
                'nivel' => 0,
            ];

        return DB::transaction(function () use ($mov, $data, $cuentaAnterior, $cuentaNueva, $validado, $asignacion, $user) {
            $mov = BancoMovimiento::whereKey($mov->id)->lockForUpdate()->firstOrFail();
            if ($mov->estado === 'ANULADO') {
                throw new InvalidArgumentException('No se puede editar un movimiento que ya fue ANULADO.');
            }

            if ($cuentaAnterior->id === $cuentaNueva->id) {
                $cuentaAnterior = CtbBanco::whereKey($cuentaAnterior->id)->lockForUpdate()->firstOrFail();
                $cuentaNueva = $cuentaAnterior;
            } elseif ($cuentaAnterior->id < $cuentaNueva->id) {
                $cuentaAnterior = CtbBanco::whereKey($cuentaAnterior->id)->lockForUpdate()->firstOrFail();
                $cuentaNueva = CtbBanco::with('cuentaContable')->whereKey($cuentaNueva->id)->lockForUpdate()->firstOrFail();
            } else {
                $cuentaNueva = CtbBanco::with('cuentaContable')->whereKey($cuentaNueva->id)->lockForUpdate()->firstOrFail();
                $cuentaAnterior = CtbBanco::whereKey($cuentaAnterior->id)->lockForUpdate()->firstOrFail();
            }

            $anteriores = $mov->toArray();
            $montoAnterior = (float) $mov->monto;
            $esSalida = $validado['es_salida'];

            // 1. Revertir saldo anterior de la cuenta origen
            $cuentaAnterior->saldo_actual = $esSalida
                ? round((float) $cuentaAnterior->saldo_actual + $montoAnterior, 2)
                : round((float) $cuentaAnterior->saldo_actual - $montoAnterior, 2);
            $cuentaAnterior->save();

            // 2. Si es transferencia, localizar espejo y revertir saldo de la cuenta destino anterior
            $espejo = null;
            if ($mov->tipo === 'TRANSFERENCIA_SALIDA') {
                $espejo = $this->buscarEspejoTransferencia($mov);
                if ($espejo && $espejo->estado !== 'ANULADO') {
                    $destAnt = CtbBanco::whereKey($espejo->cuenta_bancaria_id)->lockForUpdate()->first();
                    if ($destAnt) {
                        $destAnt->saldo_actual = round((float) $destAnt->saldo_actual - (float) $espejo->monto, 2);
                        $destAnt->save();
                    }
                }
            }

            // 3. Refrescar y aplicar nuevo saldo en cuenta origen
            $cuentaNueva->refresh();
            $cuentaNueva->saldo_actual = $esSalida
                ? round((float) $cuentaNueva->saldo_actual - $validado['monto'], 2)
                : round((float) $cuentaNueva->saldo_actual + $validado['monto'], 2);
            $cuentaNueva->save();

            $dest = $validado['cuenta_destino']
                ? CtbBanco::whereKey($validado['cuenta_destino']->id)->lockForUpdate()->first()
                : null;
            $fuenteFondoId = array_key_exists('fuente_fondo_id', $data)
                ? (!empty($data['fuente_fondo_id']) ? (int) $data['fuente_fondo_id'] : null)
                : $mov->fuente_fondo_id;

            // 4. Actualizar movimiento principal
            $mov->update([
                'cuenta_bancaria_id' => $cuentaNueva->id,
                'sucursal_id' => $asignacion['sucursal_id'],
                'numero_documento' => $validado['numero_documento'],
                'fecha' => $validado['fecha'],
                'fecha_contable' => $validado['fecha_contable'],
                'fecha_bancaria' => $data['fecha_bancaria'] ?? $validado['fecha'],
                'beneficiario' => $validado['beneficiario'],
                'destino' => $validado['destino'],
                'proveedor_id' => array_key_exists('proveedor_id', $data) ? $data['proveedor_id'] : $mov->proveedor_id,
                'concepto' => $validado['concepto'],
                'cantidad_letras' => $validado['cantidad_letras'],
                'negociable' => array_key_exists('negociable', $data) ? (bool) $data['negociable'] : $mov->negociable,
                'monto' => $validado['monto'],
                'cuenta_destino_id' => $dest?->id,
                'fuente_fondo_id' => $fuenteFondoId,
                'usuario_asignado_id' => $asignacion['usuario_asignado_id'],
                'tipo_asignacion' => $asignacion['tipo_asignacion'],
            ]);

            // 5. Actualizar o crear espejo si es transferencia
            if ($mov->tipo === 'TRANSFERENCIA_SALIDA' && $dest) {
                $dest->refresh();
                $payloadEspejo = [
                    'cuenta_bancaria_id' => $dest->id,
                    'sucursal_id' => $dest->sucursal_id,
                    'tipo' => 'TRANSFERENCIA_ENTRADA',
                    'numero_documento' => $mov->numero_documento,
                    'fecha' => $mov->fecha,
                    'fecha_contable' => $mov->fecha_contable,
                    'fecha_bancaria' => $mov->fecha_bancaria,
                    'beneficiario' => $dest->nombre_banco,
                    'destino' => $mov->destino,
                    'concepto' => "Transferencia recibida de {$cuentaNueva->nombre_banco} — {$mov->concepto}",
                    'cantidad_letras' => $mov->cantidad_letras,
                    'negociable' => true,
                    'monto' => $validado['monto'],
                    'diario_id' => $mov->diario_id,
                    'cuenta_destino_id' => $cuentaNueva->id,
                    'usuario_asignado_id' => $asignacion['usuario_asignado_id'],
                    'tipo_asignacion' => $asignacion['tipo_asignacion'],
                    'fuente_fondo_id' => $fuenteFondoId,
                ];

                if ($espejo) {
                    $espejo->update($payloadEspejo);
                } else {
                    $payloadEspejo['estado'] = 'EMITIDO';
                    $payloadEspejo['emitido'] = 0;
                    $payloadEspejo['conciliado'] = false;
                    $payloadEspejo['usuario_id'] = $user?->id ?? $mov->usuario_id;
                    BancoMovimiento::create($payloadEspejo);
                }

                $dest->saldo_actual = round((float) $dest->saldo_actual + $validado['monto'], 2);
                $dest->save();
            }

            // 6. Reemplazar detalles y descartar pendientes AF previos
            BancoMovimientoDetalle::where('banco_movimiento_id', $mov->id)->delete();
            if (Schema::hasTable('af_bandeja_pendientes')) {
                DB::table('af_bandeja_pendientes')
                    ->where('origen_modulo', 'BANCOS')
                    ->where('origen_id', $mov->id)
                    ->where('estado', 'PENDIENTE')
                    ->update(['estado' => 'DESCARTADO', 'updated_at' => now()]);
            }

            foreach ($validado['lineas_detalle'] as $ld) {
                $detRow = BancoMovimientoDetalle::create([
                    'banco_movimiento_id' => $mov->id,
                    'cuenta_contable_id' => $ld['cuenta_contable_id'],
                    'descripcion' => $ld['descripcion'],
                    'debe' => $ld['debe'],
                    'haber' => $ld['haber'],
                    'es_depreciable' => $ld['es_depreciable'],
                    'af_categoria_id' => $ld['af_categoria_id'],
                ]);

                $this->enviarABandejaDepreciableSiAplica(
                    $detRow,
                    $mov,
                    (int) $asignacion['sucursal_id'],
                    $mov->proveedor_id
                );
            }

            // 7. Actualizar cabecera y líneas de la póliza contable
            if ($mov->diario_id) {
                $diario = CtbDiario::find($mov->diario_id);
                if ($diario) {
                    $tipoPolizaId = TiposPolizaBancaria::idDe($validado['tipo_poliza_codigo']);
                    $glosa = $mov->tipo === 'TRANSFERENCIA_SALIDA' && $dest
                        ? "Transferencia interna {$cuentaNueva->nombre_banco} → {$dest->nombre_banco} #{$mov->numero_documento}"
                        : "{$mov->tipo} #{$mov->numero_documento} ({$cuentaNueva->nombre_banco}) — {$mov->concepto}";

                    $diario->update([
                        'tipo_poliza_id' => $tipoPolizaId,
                        'numero_documento' => mb_substr($mov->numero_documento, 0, 50),
                        'doc_banco' => mb_substr($mov->numero_documento, 0, 60),
                        'cod_aux' => TiposPolizaBancaria::COD_AUX_DEPOSITOS,
                        'glosa' => $glosa,
                        'fecha_documento' => $validado['fecha'],
                        'fecha_contabilizacion' => $validado['fecha_contable'],
                        'sucursal_id' => $asignacion['sucursal_id'],
                        'centro_costo_sucursal_id' => $asignacion['sucursal_id'],
                        'usuario_asignado_id' => $asignacion['usuario_asignado_id'],
                        'fuente_fondo_id' => $fuenteFondoId,
                    ]);

                    $this->sincronizarMovimientosDiarioAuditado($diario, $validado['lineas_poliza'], (string) $mov->concepto, $fuenteFondoId);
                }
            }

            AuditoriaService::log(
                modulo: 'bancos',
                accion: 'actualizar',
                tabla: 'banco_movimientos',
                registroId: (string) $mov->id,
                datosAnteriores: $anteriores,
                datosNuevos: $mov->toArray(),
                descripcion: "Movimiento {$mov->tipo} #{$mov->numero_documento} actualizado (Q" . number_format($validado['monto'], 2) . ")"
            );

            return $mov->fresh(['detalles.cuentaContable', 'cuentaBancaria', 'diario.movimientos', 'fuenteFondo']);
        });
    }

    /**
     * Actualiza líneas de una póliza contable in-place y registra snapshot en auditoría
     * para evitar borrado físico sin trazabilidad de `ctb_movimientos`.
     */
    private function sincronizarMovimientosDiarioAuditado(
        CtbDiario $diario,
        array $lineasPoliza,
        string $conceptoDefault,
        ?int $fuenteFondoDefault = null
    ): void {
        $existentes = CtbMovimiento::where('diario_id', $diario->id)->orderBy('id')->get()->values();
        $anteriores = $existentes->toArray();

        foreach (array_values($lineasPoliza) as $idx => $lp) {
            $datos = [
                'diario_id' => $diario->id,
                'cuenta_contable_id' => (int) $lp['cuenta_contable_id'],
                'debe' => round((float) ($lp['debe'] ?? 0), 2),
                'haber' => round((float) ($lp['haber'] ?? 0), 2),
                'numero_comprobante' => $diario->numero_comprobante,
                'detalle' => $lp['detalle'] ?? $conceptoDefault,
                'proveedor_id' => $lp['proveedor_id'] ?? null,
                'banco_ctb_id' => $lp['banco_ctb_id'] ?? null,
                'fuente_fondo_id' => $lp['fuente_fondo_id'] ?? $fuenteFondoDefault,
            ];

            if (isset($existentes[$idx])) {
                $existentes[$idx]->update($datos);
            } else {
                CtbMovimiento::create($datos);
            }
        }

        if ($existentes->count() > count($lineasPoliza)) {
            for ($i = count($lineasPoliza); $i < $existentes->count(); $i++) {
                $existentes[$i]->delete();
            }
        }

        AuditoriaService::log(
            modulo: 'contabilidad',
            accion: 'actualizar_lineas_poliza',
            tabla: 'ctb_movimientos',
            registroId: (string) $diario->id,
            datosAnteriores: $anteriores,
            datosNuevos: array_values($lineasPoliza),
            descripcion: "Actualización auditada de póliza {$diario->numero_comprobante}"
        );
    }

    public function eliminarMovimiento(int $id, ?int $userId = null): void
    {
        $userId = $userId ?? Auth::id();
        $mov = BancoMovimiento::findOrFail($id);

        if ($mov->tipo === 'TRANSFERENCIA_ENTRADA') {
            throw new InvalidArgumentException('Debe eliminar la transferencia desde el movimiento de salida origen.');
        }

        $fecha = $mov->fecha_contable?->toDateString() ?? $mov->fecha?->toDateString() ?? now()->toDateString();

        $this->periodoService->asegurarPeriodoAbierto($fecha, $mov->sucursal_id);

        DB::transaction(function () use ($mov, $userId) {
            $mov = BancoMovimiento::whereKey($mov->id)->lockForUpdate()->firstOrFail();
            $anteriores = $mov->toArray();
            $cuenta = CtbBanco::whereKey($mov->cuenta_bancaria_id)->lockForUpdate()->first();

            if ($cuenta && $mov->estado !== 'ANULADO') {
                $esSalida = in_array($mov->tipo, ['CHEQUE', 'NOTA_DEBITO', 'TRANSFERENCIA_SALIDA'], true);
                $cuenta->saldo_actual = $esSalida
                    ? round((float) $cuenta->saldo_actual + (float) $mov->monto, 2)
                    : round((float) $cuenta->saldo_actual - (float) $mov->monto, 2);
                $cuenta->save();
            }

            // Si es transferencia interna activa, revertir y soft-delete espejo en destino
            if ($mov->tipo === 'TRANSFERENCIA_SALIDA' && $mov->estado !== 'ANULADO') {
                $espejo = $this->buscarEspejoTransferencia($mov);
                if ($espejo && $espejo->estado !== 'ANULADO') {
                    $dest = CtbBanco::whereKey($espejo->cuenta_bancaria_id)->lockForUpdate()->first();
                    if ($dest) {
                        $dest->saldo_actual = round((float) $dest->saldo_actual - (float) $espejo->monto, 2);
                        $dest->save();
                    }
                    $espejo->deleted_by = $userId;
                    $espejo->save();
                    $espejo->delete();
                }
            }

            if ($mov->diario_id) {
                $diario = CtbDiario::find($mov->diario_id);
                if ($diario) {
                    $diario->estado = 'anulado';
                    $diario->deleted_by = $userId;
                    $diario->save();
                    $diario->delete();
                }
            }

            if (Schema::hasTable('af_bandeja_pendientes')) {
                DB::table('af_bandeja_pendientes')
                    ->where('origen_modulo', 'BANCOS')
                    ->where('origen_id', $mov->id)
                    ->where('estado', 'PENDIENTE')
                    ->update(['estado' => 'DESCARTADO', 'updated_at' => now()]);
            }

            $mov->deleted_by = $userId;
            $mov->save();
            $mov->delete();

            AuditoriaService::log(
                modulo: 'bancos',
                accion: 'eliminar',
                tabla: 'banco_movimientos',
                registroId: (string) $mov->id,
                datosAnteriores: $anteriores,
                descripcion: "Eliminación lógica (soft-delete) {$mov->tipo} #{$mov->numero_documento}"
            );
        });
    }

    private function sincronizarAdicionalesCheque(BancoMovimiento $mov, array $adicionales): void
    {
        BancoChequeAdicional::where('banco_movimiento_id', $mov->id)->delete();

        foreach ($adicionales as $item) {
            $catalogoId = (int) ($item['catalogo_id'] ?? 0);
            $valor = trim((string) ($item['valor'] ?? ''));
            if ($catalogoId <= 0 || $valor === '') {
                continue;
            }
            BancoChequeAdicional::updateOrCreate(
                [
                    'catalogo_id' => $catalogoId,
                    'banco_movimiento_id' => $mov->id,
                ],
                ['valor' => mb_substr($valor, 0, 50)]
            );
        }
    }

    public function marcarEntregado(int $id, ?int $userId = null): BancoMovimiento
    {
        $userId = $userId ?? Auth::id();
        $mov = BancoMovimiento::findOrFail($id);

        if ($mov->estado !== 'EMITIDO') {
            throw new InvalidArgumentException("Solo se puede marcar como ENTREGADO un documento en estado EMITIDO (actual: {$mov->estado}).");
        }

        $anteriores = $mov->toArray();
        $mov->estado = 'ENTREGADO';
        $mov->entregado_por = $userId;
        $mov->entregado_en = now();
        $mov->save();

        AuditoriaService::log(
            modulo: 'bancos',
            accion: 'actualizar',
            tabla: 'banco_movimientos',
            registroId: (string) $mov->id,
            datosAnteriores: $anteriores,
            datosNuevos: $mov->toArray(),
            descripcion: "Cheque/Documento #{$mov->numero_documento} marcado como ENTREGADO"
        );

        return $mov;
    }

    /**
     * Repone un cheque dañado: anula el cheque original conservando correlativo y crea
     * uno nuevo con el siguiente número sin anular el crédito prendario ni revertir la póliza.
     *
     * @return array{cheque_anulado: BancoMovimiento, cheque_nuevo: BancoMovimiento}
     */
    public function reponerChequeDanado(
        int $id,
        string $motivo,
        ?string $nuevoNumero = null,
        ?int $userId = null
    ): array {
        $userId = $userId ?? Auth::id();
        $motivo = trim($motivo);
        if ($motivo === '') {
            throw new InvalidArgumentException('Debe indicar el motivo de reposición del cheque dañado.');
        }

        return DB::transaction(function () use ($id, $motivo, $nuevoNumero, $userId) {
            $orig = BancoMovimiento::whereKey($id)->lockForUpdate()->firstOrFail();

            if ($orig->tipo !== 'CHEQUE') {
                throw new InvalidArgumentException('Solo se pueden reponer movimientos de tipo CHEQUE.');
            }
            if ($orig->estado === 'ANULADO' || (int) $orig->emitido === 2) {
                throw new InvalidArgumentException('El cheque ya se encuentra anulado.');
            }
            if ($orig->conciliado) {
                throw new InvalidArgumentException('No se puede reponer un cheque ya conciliado.');
            }

            $fechaEval = $orig->fecha_contable?->toDateString() ?? $orig->fecha?->toDateString() ?? now()->toDateString();
            $this->periodoService->asegurarPeriodoAbierto($fechaEval, $orig->sucursal_id);

            $cuenta = CtbBanco::whereKey($orig->cuenta_bancaria_id)->lockForUpdate()->firstOrFail();

            $numNuevo = trim((string) $nuevoNumero) !== ''
                ? trim((string) $nuevoNumero)
                : (string) $this->siguienteNumeroCheque($cuenta->id);

            $existe = BancoMovimiento::where('cuenta_bancaria_id', $cuenta->id)
                ->where('tipo', 'CHEQUE')
                ->where('numero_documento', $numNuevo)
                ->exists();
            if ($existe) {
                throw new InvalidArgumentException("El cheque No. {$numNuevo} ya existe en la cuenta {$cuenta->numero_cuenta}.");
            }

            $orig->estado = 'ANULADO';
            $orig->emitido = 2;
            $orig->motivo_anulacion = mb_substr("Reposición por cheque dañado: {$motivo}", 0, 255);
            $orig->anulado_por = $userId;
            $orig->anulado_en = now();
            $orig->save();

            $nuevoData = [
                'cuenta_bancaria_id' => $orig->cuenta_bancaria_id,
                'sucursal_id' => $orig->sucursal_id,
                'tipo' => 'CHEQUE',
                'numero_documento' => $numNuevo,
                'fecha' => $orig->fecha,
                'fecha_contable' => $orig->fecha_contable ?? $orig->fecha,
                'fecha_bancaria' => $orig->fecha_bancaria ?? $orig->fecha,
                'beneficiario' => $orig->beneficiario,
                'destino' => $orig->destino,
                'proveedor_id' => $orig->proveedor_id,
                'concepto' => $orig->concepto,
                'cantidad_letras' => $orig->cantidad_letras,
                'negociable' => $orig->negociable,
                'monto' => $orig->monto,
                'estado' => 'EMITIDO',
                'emitido' => 0,
                'conciliado' => false,
                'diario_id' => $orig->diario_id,
                'fuente_fondo_id' => $orig->fuente_fondo_id,
                'usuario_id' => $userId,
                'usuario_asignado_id' => $orig->usuario_asignado_id,
                'tipo_asignacion' => $orig->tipo_asignacion,
            ];

            if (Schema::hasColumn('banco_movimientos', 'credito_prendario_id')) {
                $nuevoData['credito_prendario_id'] = $orig->credito_prendario_id;
            }
            if (Schema::hasColumn('banco_movimientos', 'desembolso_medio_id')) {
                $nuevoData['desembolso_medio_id'] = $orig->desembolso_medio_id;
            }
            if (Schema::hasColumn('banco_movimientos', 'cheque_reemplazado_id')) {
                $nuevoData['cheque_reemplazado_id'] = $orig->id;
            }

            $nuevo = BancoMovimiento::create($nuevoData);

            // Clonar detalles y campos adicionales
            $detallesOrig = BancoMovimientoDetalle::where('banco_movimiento_id', $orig->id)->get();
            foreach ($detallesOrig as $det) {
                BancoMovimientoDetalle::create([
                    'banco_movimiento_id' => $nuevo->id,
                    'cuenta_contable_id' => $det->cuenta_contable_id,
                    'descripcion' => $det->descripcion,
                    'debe' => $det->debe,
                    'haber' => $det->haber,
                    'es_depreciable' => $det->es_depreciable,
                    'af_categoria_id' => $det->af_categoria_id,
                ]);
            }

            if (Schema::hasTable('banco_cheque_adicionales')) {
                $adicionalesOrig = DB::table('banco_cheque_adicionales')
                    ->where('banco_movimiento_id', $orig->id)
                    ->get();
                foreach ($adicionalesOrig as $ad) {
                    DB::table('banco_cheque_adicionales')->insert([
                        'catalogo_id' => $ad->catalogo_id,
                        'banco_movimiento_id' => $nuevo->id,
                        'valor' => $ad->valor,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            // Re-enlazar medio de desembolso sin tocar el crédito prendario
            if (
                Schema::hasTable('credito_desembolso_medios')
                && !empty($orig->desembolso_medio_id)
            ) {
                DB::table('credito_desembolso_medios')
                    ->where('id', $orig->desembolso_medio_id)
                    ->update([
                        'banco_movimiento_id' => $nuevo->id,
                        'referencia' => $numNuevo,
                        'updated_at' => now(),
                    ]);
            }

            // Actualizar referencia bancaria de la póliza contable (sin anularla)
            if ($orig->diario_id) {
                $diario = CtbDiario::find($orig->diario_id);
                if ($diario) {
                    $diario->doc_banco = mb_substr($numNuevo, 0, 60);
                    $nota = " (Repuesto Chq #{$orig->numero_documento} -> #{$numNuevo})";
                    if (!str_contains((string) $diario->glosa, $nota)) {
                        $diario->glosa = trim((string) $diario->glosa) . $nota;
                    }
                    $diario->save();
                }
            }

            if (is_numeric($numNuevo)) {
                $numInt = (int) $numNuevo;
                if ($numInt >= (int) $cuenta->correlativo_cheque_actual) {
                    $cuenta->correlativo_cheque_actual = $numInt + 1;
                    $cuenta->save();
                }
            }

            AuditoriaService::log(
                modulo: 'bancos',
                accion: 'reponer_cheque',
                tabla: 'banco_movimientos',
                registroId: (string) $nuevo->id,
                datosAnteriores: ['cheque_anulado_id' => $orig->id, 'numero_anterior' => $orig->numero_documento],
                datosNuevos: ['cheque_nuevo_id' => $nuevo->id, 'numero_nuevo' => $numNuevo, 'motivo' => $motivo],
                descripcion: "Reposición de cheque dañado #{$orig->numero_documento} por #{$numNuevo}: {$motivo}"
            );

            return [
                'cheque_anulado' => $orig->fresh(),
                'cheque_nuevo' => $nuevo->fresh(['detalles', 'adicionales', 'cuentaBancaria']),
            ];
        });
    }

    public function anularMovimiento(int $id, string $motivo, ?int $userId = null): BancoMovimiento
    {
        $userId = $userId ?? Auth::id();
        $mov = BancoMovimiento::findOrFail($id);

        if ($mov->estado === 'ANULADO' || $mov->emitido === 2) {
            throw new InvalidArgumentException('El movimiento ya se encuentra anulado.');
        }

        $fechaEval = $mov->fecha_contable?->toDateString() ?? $mov->fecha?->toDateString() ?? now()->toDateString();
        $this->periodoService->asegurarPeriodoAbierto($fechaEval, $mov->sucursal_id);

        return DB::transaction(function () use ($mov, $motivo, $userId) {
            $mov = BancoMovimiento::whereKey($mov->id)->lockForUpdate()->firstOrFail();
            if ($mov->estado === 'ANULADO' || $mov->emitido === 2) {
                throw new InvalidArgumentException('El movimiento ya se encuentra anulado.');
            }

            $anteriores = $mov->toArray();
            $cuenta = CtbBanco::whereKey($mov->cuenta_bancaria_id)->lockForUpdate()->firstOrFail();

            // Ciclo Microsystem Plus para CHEQUE: preservar correlativo y registro, poner montos/líneas en 0 y sufijo '(CHEQUE ANULADO)'
            if ($mov->tipo === 'CHEQUE') {
                $montoOriginal = (float) $mov->monto;

                if ($mov->diario_id) {
                    $diarioOrig = CtbDiario::find($mov->diario_id);
                    if ($diarioOrig) {
                        $glosaActual = (string) ($diarioOrig->glosa ?? '');
                        if (!str_contains($glosaActual, '(CHEQUE ANULADO)')) {
                            $diarioOrig->glosa = trim($glosaActual) . ' (CHEQUE ANULADO)';
                        }
                        $diarioOrig->motivo_anulacion = $motivo;
                        $diarioOrig->anulado_por = $userId;
                        $diarioOrig->fecha_anulacion = now();
                        $diarioOrig->editable = false;
                        $diarioOrig->save();

                        // Query Builder directo para poner debe=0, haber=0 sin disparar validarDebeHaber()
                        DB::table('ctb_movimientos')
                            ->where('diario_id', $diarioOrig->id)
                            ->update(['debe' => 0.00, 'haber' => 0.00]);
                    }
                }

                $mov->update([
                    'monto' => 0.00,
                    'emitido' => 2,
                    'estado' => 'ANULADO',
                    'conciliado' => false,
                    'motivo_anulacion' => $motivo,
                    'diario_anulacion_id' => $mov->diario_id,
                    'anulado_por' => $userId,
                    'anulado_en' => now(),
                ]);

                $cuenta->saldo_actual = round((float) $cuenta->saldo_actual + $montoOriginal, 2);
                $cuenta->save();
            } else {
                // Reversión contable para depósitos / NC / ND / transferencias
                $diarioAnulacionId = null;
                if ($mov->diario_id) {
                    $diarioOrig = CtbDiario::with('movimientos')->find($mov->diario_id);
                    if ($diarioOrig && $diarioOrig->movimientos->isNotEmpty()) {
                        $lineasRev = $diarioOrig->movimientos->map(fn ($m) => [
                            'cuenta_contable_id' => (int) $m->cuenta_contable_id,
                            'debe' => round((float) $m->haber, 2),
                            'haber' => round((float) $m->debe, 2),
                            'detalle' => "ANULACIÓN: {$m->detalle}",
                            'proveedor_id' => $m->proveedor_id,
                            'banco_ctb_id' => $m->banco_ctb_id,
                        ])->values()->all();

                        $diarioRev = $this->crearPolizaBancaria(
                            tipoCodigo: 'PD',
                            tipoOrigen: 'ajuste',
                            fecha: $mov->fecha->toDateString(),
                            numeroDocumento: "ANU-{$mov->numero_documento}",
                            glosa: "Anulación {$mov->tipo} #{$mov->numero_documento}: {$motivo}",
                            sucursalId: (int) ($mov->sucursal_id ?: $cuenta->sucursal_id),
                            monedaId: (int) $diarioOrig->moneda_id,
                            lineas: $lineasRev,
                            userId: $userId
                        );
                        $diarioAnulacionId = $diarioRev->id;
                    }
                }

                $mov->update([
                    'estado' => 'ANULADO',
                    'conciliado' => false,
                    'motivo_anulacion' => $motivo,
                    'diario_anulacion_id' => $diarioAnulacionId,
                    'anulado_por' => $userId,
                    'anulado_en' => now(),
                ]);

                $esSalida = in_array($mov->tipo, ['NOTA_DEBITO', 'TRANSFERENCIA_SALIDA'], true);
                $cuenta->saldo_actual = $esSalida
                    ? round((float) $cuenta->saldo_actual + (float) $mov->monto, 2)
                    : round((float) $cuenta->saldo_actual - (float) $mov->monto, 2);
                $cuenta->save();

                // Si es transferencia interna, anular también el espejo en cuenta destino y revertir su saldo
                if ($mov->tipo === 'TRANSFERENCIA_SALIDA' && $mov->cuenta_destino_id) {
                    $espejo = BancoMovimiento::where('cuenta_bancaria_id', $mov->cuenta_destino_id)
                        ->where('tipo', 'TRANSFERENCIA_ENTRADA')
                        ->where('numero_documento', $mov->numero_documento)
                        ->where('estado', '!=', 'ANULADO')
                        ->first();
                    if ($espejo) {
                        $espejo->update([
                            'estado' => 'ANULADO',
                            'conciliado' => false,
                            'motivo_anulacion' => "Anulación espejo: {$motivo}",
                            'diario_anulacion_id' => $diarioAnulacionId,
                            'anulado_por' => $userId,
                            'anulado_en' => now(),
                        ]);
                        $dest = CtbBanco::find($espejo->cuenta_bancaria_id);
                        if ($dest) {
                            $dest->saldo_actual = round((float) $dest->saldo_actual - (float) $espejo->monto, 2);
                            $dest->save();
                        }
                    }
                }
            }

            // Descartar líneas pendientes en Activos Fijos vinculadas a este movimiento
            if (Schema::hasTable('af_bandeja_pendientes')) {
                DB::table('af_bandeja_pendientes')
                    ->where('origen_modulo', 'BANCOS')
                    ->where('origen_id', $mov->id)
                    ->where('estado', 'PENDIENTE')
                    ->update(['estado' => 'DESCARTADO', 'updated_at' => now()]);
            }

            AuditoriaService::log(
                modulo: 'bancos',
                accion: 'anular',
                tabla: 'banco_movimientos',
                registroId: (string) $mov->id,
                datosAnteriores: $anteriores,
                datosNuevos: $mov->toArray(),
                descripcion: "Anulado {$mov->tipo} #{$mov->numero_documento}: {$motivo}"
            );

            return $mov->fresh(['diario', 'diarioAnulacion', 'cuentaBancaria']);
        });
    }

    // ==================== 4. CHEQUES RECIBIDOS EN COMPENSACIÓN ====================

    public function registrarChequeRecibido(array $data, ?int $userId = null): BancoChequeRecibido
    {
        $userId = $userId ?? Auth::id();
        $cuenta = CtbBanco::findOrFail((int) $data['cuenta_bancaria_id']);
        $fechaRecepcion = $data['fecha_recepcion'];
        $fechaDeposito = $data['fecha_deposito'] ?? $fechaRecepcion;

        $this->periodoService->asegurarPeriodoAbierto($fechaRecepcion, $cuenta->sucursal_id);
        if ($fechaDeposito !== $fechaRecepcion) {
            $this->periodoService->asegurarPeriodoAbierto($fechaDeposito, $cuenta->sucursal_id);
        }

        if (!empty($data['cuenta_contrapartida_id'])) {
            $this->validarCuentaDetalle((int) $data['cuenta_contrapartida_id']);
        }

        return DB::transaction(function () use ($data, $cuenta, $fechaRecepcion, $fechaDeposito, $userId) {
            $monto = round((float) $data['monto'], 2);
            $observacion = !empty($data['observacion']) ? trim((string) $data['observacion']) : null;

            $chq = BancoChequeRecibido::create([
                'cuenta_bancaria_id' => $cuenta->id,
                'cuenta_contrapartida_id' => $data['cuenta_contrapartida_id'] ?? null,
                'sucursal_id' => $cuenta->sucursal_id,
                'numero_cheque' => trim((string) $data['numero_cheque']),
                'banco_emisor' => trim((string) $data['banco_emisor']),
                'librador' => $data['librador'] ?? null,
                'fecha_recepcion' => $fechaRecepcion,
                'fecha_deposito' => $fechaDeposito,
                'observacion' => $observacion,
                'monto' => $monto,
                'estado' => 'EN_COMPENSACION',
                'usuario_id' => $userId,
            ]);

            if (!empty($data['registrar_poliza_deposito'])) {
                $contrapartidaId = !empty($data['cuenta_contrapartida_id'])
                    ? $this->validarCuentaDetalle((int) $data['cuenta_contrapartida_id'])->id
                    : $this->resolverCuentaContrapartidaDefault('caja', (int) $cuenta->cuenta_contable_id);

                $diario = $this->crearPolizaBancaria(
                    tipoCodigo: TiposPolizaBancaria::DEPOSITO,
                    tipoOrigen: 'caja',
                    fecha: $fechaDeposito,
                    numeroDocumento: "CHQREC-{$chq->numero_cheque}",
                    glosa: "Depósito de cheque recibido en compensación #{$chq->numero_cheque} ({$chq->banco_emisor})",
                    sucursalId: (int) $cuenta->sucursal_id,
                    monedaId: (int) $cuenta->moneda_id,
                    lineas: [
                        [
                            'cuenta_contable_id' => (int) $cuenta->cuenta_contable_id,
                            'debe' => $monto,
                            'haber' => 0.00,
                            'detalle' => "Cheque en compensación #{$chq->numero_cheque}",
                            'banco_ctb_id' => $cuenta->id,
                        ],
                        [
                            'cuenta_contable_id' => $contrapartidaId,
                            'debe' => 0.00,
                            'haber' => $monto,
                            'detalle' => "Depósito cheque {$chq->banco_emisor} #{$chq->numero_cheque}",
                            'banco_ctb_id' => null,
                        ],
                    ],
                    userId: $userId,
                    fechaContable: $fechaDeposito,
                    codAux: TiposPolizaBancaria::COD_AUX_DEPOSITOS,
                    docBanco: $chq->numero_cheque
                );

                $chq->diario_id = $diario->id;
                $chq->save();

                $cuenta->saldo_actual = round((float) $cuenta->saldo_actual + $monto, 2);
                $cuenta->save();
            }

            AuditoriaService::log(
                modulo: 'bancos',
                accion: 'crear',
                tabla: 'banco_cheques_recibidos',
                registroId: (string) $chq->id,
                datosNuevos: $chq->toArray(),
                descripcion: "Cheque recibido en compensación #{$chq->numero_cheque} ({$chq->banco_emisor}) Q" . number_format((float) $chq->monto, 2)
            );

            return $chq->fresh(['cuentaBancaria', 'diario']);
        });
    }

    public function resolverChequeRecibido(int $id, array $data, ?int $userId = null): BancoChequeRecibido
    {
        $userId = $userId ?? Auth::id();
        $chq = BancoChequeRecibido::findOrFail($id);

        if ($chq->estado !== 'EN_COMPENSACION') {
            throw new InvalidArgumentException('Solo pueden resolverse cheques en estado EN_COMPENSACION.');
        }

        if ($data['estado'] === 'RECHAZADO' && trim((string) ($data['motivo_rechazo'] ?? '')) === '') {
            throw new InvalidArgumentException('Debe indicar el motivo del rechazo del cheque.');
        }

        $fechaResolucion = $data['fecha_resolucion'] ?? now()->toDateString();
        $cuenta = CtbBanco::findOrFail($chq->cuenta_bancaria_id);
        $this->periodoService->asegurarPeriodoAbierto($fechaResolucion, $cuenta->sucursal_id);

        return DB::transaction(function () use ($chq, $data, $fechaResolucion, $cuenta, $userId) {
            $anteriores = $chq->toArray();
            $monto = round((float) $chq->monto, 2);

            $chq->estado = $data['estado'];
            $chq->fecha_resolucion = $fechaResolucion;
            $chq->motivo_rechazo = $data['motivo_rechazo'] ?? null;
            if (array_key_exists('observacion', $data)) {
                $chq->observacion = trim((string) ($data['observacion'] ?? '')) ?: null;
            }

            if ($data['estado'] === 'ACREDITADO' && !$chq->diario_id) {
                $contrapartidaId = !empty($data['cuenta_contrapartida_id'])
                    ? $this->validarCuentaDetalle((int) $data['cuenta_contrapartida_id'])->id
                    : ($chq->cuenta_contrapartida_id
                        ? $this->validarCuentaDetalle((int) $chq->cuenta_contrapartida_id)->id
                        : $this->resolverCuentaContrapartidaDefault('caja', (int) $cuenta->cuenta_contable_id));

                $diario = $this->crearPolizaBancaria(
                    tipoCodigo: TiposPolizaBancaria::DEPOSITO,
                    tipoOrigen: 'caja',
                    fecha: $fechaResolucion,
                    numeroDocumento: "CHQREC-{$chq->numero_cheque}",
                    glosa: "Acreditación cheque recibido #{$chq->numero_cheque} ({$chq->banco_emisor})",
                    sucursalId: (int) $cuenta->sucursal_id,
                    monedaId: (int) $cuenta->moneda_id,
                    lineas: [
                        [
                            'cuenta_contable_id' => (int) $cuenta->cuenta_contable_id,
                            'debe' => $monto,
                            'haber' => 0.00,
                            'detalle' => "Cheque acreditado #{$chq->numero_cheque}",
                            'banco_ctb_id' => $cuenta->id,
                        ],
                        [
                            'cuenta_contable_id' => $contrapartidaId,
                            'debe' => 0.00,
                            'haber' => $monto,
                            'detalle' => "Compensación cheque {$chq->banco_emisor} #{$chq->numero_cheque}",
                            'banco_ctb_id' => null,
                        ],
                    ],
                    userId: $userId,
                    fechaContable: $fechaResolucion,
                    codAux: TiposPolizaBancaria::COD_AUX_DEPOSITOS,
                    docBanco: $chq->numero_cheque
                );

                $chq->diario_id = $diario->id;
                $cuenta->saldo_actual = round((float) $cuenta->saldo_actual + $monto, 2);
                $cuenta->save();
            } elseif ($data['estado'] === 'RECHAZADO' && $chq->diario_id) {
                $diarioOrig = CtbDiario::with('movimientos')->find($chq->diario_id);
                if ($diarioOrig && $diarioOrig->movimientos->isNotEmpty()) {
                    $lineasRev = $diarioOrig->movimientos->map(fn ($m) => [
                        'cuenta_contable_id' => (int) $m->cuenta_contable_id,
                        'debe' => round((float) $m->haber, 2),
                        'haber' => round((float) $m->debe, 2),
                        'detalle' => "RECHAZO CHEQUE #{$chq->numero_cheque}: {$chq->motivo_rechazo}",
                        'banco_ctb_id' => $m->banco_ctb_id,
                    ])->values()->all();

                    $diarioRev = $this->crearPolizaBancaria(
                        tipoCodigo: 'PD',
                        tipoOrigen: 'ajuste',
                        fecha: $fechaResolucion,
                        numeroDocumento: "RECH-{$chq->numero_cheque}",
                        glosa: "Reverso por rechazo cheque #{$chq->numero_cheque}: {$chq->motivo_rechazo}",
                        sucursalId: (int) $cuenta->sucursal_id,
                        monedaId: (int) $diarioOrig->moneda_id,
                        lineas: $lineasRev,
                        userId: $userId,
                        fechaContable: $fechaResolucion,
                        codAux: TiposPolizaBancaria::COD_AUX_DEPOSITOS,
                        docBanco: $chq->numero_cheque
                    );
                    $chq->diario_reverso_id = $diarioRev->id;

                    $cuenta->saldo_actual = round((float) $cuenta->saldo_actual - $monto, 2);
                    $cuenta->save();
                }
            }

            $chq->save();

            AuditoriaService::log(
                modulo: 'bancos',
                accion: 'actualizar',
                tabla: 'banco_cheques_recibidos',
                registroId: (string) $chq->id,
                datosAnteriores: $anteriores,
                datosNuevos: $chq->toArray(),
                descripcion: "Cheque recibido #{$chq->numero_cheque} marcado como {$chq->estado}"
            );

            return $chq->fresh(['cuentaBancaria', 'diario', 'diarioReverso']);
        });
    }

    // ==================== 5. CONCILIACIÓN BANCARIA INTERACTIVA (FASE 4: 5 FALLBACKS Y ARRASTRE) ====================

    private function validarCuentaYRangoConciliacion(int $cuentaBancoId, string $fechaInicio, string $fechaFin): CtbBanco
    {
        $cuenta = CtbBanco::with('banco', 'cuentaContable', 'moneda')->findOrFail($cuentaBancoId);
        if ($cuenta->estado !== 'activa') {
            throw new InvalidArgumentException('La cuenta bancaria seleccionada no está activa.');
        }
        if (!$cuenta->cuenta_contable_id) {
            throw new InvalidArgumentException('La cuenta bancaria no tiene una cuenta contable de detalle asociada.');
        }
        $this->validarCuentaDetalle((int) $cuenta->cuenta_contable_id);

        $ini = Carbon::parse($fechaInicio);
        $fin = Carbon::parse($fechaFin);
        if ($ini->gt($fin)) {
            throw new InvalidArgumentException('La fecha de inicio no puede ser mayor que la fecha fin.');
        }
        if ($ini->year !== $fin->year) {
            throw new InvalidArgumentException('No se permite conciliar rangos que crucen dos años calendario distintos.');
        }

        return $cuenta;
    }

    private function consultarDiariosCuenta(
        int $cuentaContableId,
        int $cuentaBancoId,
        string $fechaInicio,
        string $fechaFin,
        ?array $soloDiarioIds = null,
        bool $antesDeFechaInicio = false
    ) {
        $idApertura = TiposPolizaBancaria::idApertura();

        $query = DB::table('ctb_movimientos')
            ->join('ctb_diario', 'ctb_diario.id', '=', 'ctb_movimientos.diario_id')
            ->leftJoin('ctb_tipo_poliza', 'ctb_tipo_poliza.id', '=', 'ctb_diario.tipo_poliza_id')
            ->where('ctb_movimientos.cuenta_contable_id', $cuentaContableId)
            ->whereNull('ctb_diario.deleted_at')
            ->where('ctb_diario.estado', '!=', 'anulado');

        if ($idApertura) {
            $query->where('ctb_diario.tipo_poliza_id', '!=', $idApertura);
        }

        if ($soloDiarioIds !== null) {
            if (empty($soloDiarioIds)) {
                return collect();
            }
            $query->whereIn('ctb_diario.id', $soloDiarioIds);
        } elseif ($antesDeFechaInicio) {
            $query->whereDate('ctb_diario.fecha_documento', '<', $fechaInicio);
        } else {
            $query->whereDate('ctb_diario.fecha_documento', '>=', $fechaInicio)
                ->whereDate('ctb_diario.fecha_documento', '<=', $fechaFin);
        }

        $rows = $query
            ->select(
                'ctb_diario.id as diario_id',
                'ctb_diario.numero_comprobante',
                'ctb_diario.fecha_documento',
                'ctb_diario.numero_documento',
                'ctb_diario.doc_banco',
                'ctb_diario.glosa',
                'ctb_diario.cod_aux',
                'ctb_tipo_poliza.codigo as tipo_poliza_codigo',
                'ctb_tipo_poliza.nombre as tipo_poliza_nombre',
                DB::raw('COALESCE(SUM(ctb_movimientos.debe), 0) as debe'),
                DB::raw('COALESCE(SUM(ctb_movimientos.haber), 0) as haber')
            )
            ->groupBy(
                'ctb_diario.id',
                'ctb_diario.numero_comprobante',
                'ctb_diario.fecha_documento',
                'ctb_diario.numero_documento',
                'ctb_diario.doc_banco',
                'ctb_diario.glosa',
                'ctb_diario.cod_aux',
                'ctb_tipo_poliza.codigo',
                'ctb_tipo_poliza.nombre'
            )
            ->orderBy('ctb_diario.fecha_documento')
            ->orderBy('ctb_diario.id')
            ->get();

        // Excluir pólizas con debe=0 y haber=0 (ej. cheques anulados)
        $rows = $rows->filter(fn ($r) => (round((float) $r->debe, 2) > 0) || (round((float) $r->haber, 2) > 0))->values();

        if ($rows->isEmpty()) {
            return collect();
        }

        $diarioIds = $rows->pluck('diario_id')->map(fn ($id) => (int) $id)->all();
        $movsByDiario = BancoMovimiento::where('cuenta_bancaria_id', $cuentaBancoId)
            ->whereIn('diario_id', $diarioIds)
            ->get()
            ->keyBy('diario_id');

        return $rows->map(function ($r) use ($movsByDiario) {
            $bm = $movsByDiario->get((int) $r->diario_id);
            $debe = round((float) $r->debe, 2);
            $haber = round((float) $r->haber, 2);
            $fechaDoc = Carbon::parse($r->fecha_documento)->toDateString();

            return [
                'diario_id' => (int) $r->diario_id,
                'banco_movimiento_id' => $bm?->id,
                'numero_comprobante' => (string) $r->numero_comprobante,
                'fecha_documento' => $fechaDoc,
                'numero_documento' => (string) ($bm?->numero_documento ?: ($r->doc_banco ?: $r->numero_documento)),
                'tipo_poliza_codigo' => strtoupper((string) ($r->tipo_poliza_codigo ?? '')),
                'tipo_poliza_nombre' => (string) ($r->tipo_poliza_nombre ?? ''),
                'cod_aux' => $r->cod_aux,
                'beneficiario' => $bm?->beneficiario ?: $bm?->destino,
                'destino' => $bm?->destino ?: $bm?->beneficiario,
                'glosa' => (string) ($r->glosa ?? ''),
                'debe' => $debe,
                'haber' => $haber,
                'monto' => $debe > 0 ? $debe : $haber,
                'tipo_movimiento' => $bm?->tipo,
                'estado_movimiento' => $bm?->estado,
            ];
        });
    }

    public function obtenerMovimientosConciliacion(
        int $cuentaBancoId,
        string $fechaInicio,
        string $fechaFin,
        ?int $conciliacionId = null,
        ?float $saldoBanco = null,
        float $ajustes = 0.0
    ): array {
        $cuenta = $this->validarCuentaYRangoConciliacion($cuentaBancoId, $fechaInicio, $fechaFin);
        $iniStr = Carbon::parse($fechaInicio)->toDateString();
        $finStr = Carbon::parse($fechaFin)->toDateString();

        $saldoInfo = $this->saldoBancoService->calcularSaldoInicial(
            (int) $cuenta->cuenta_contable_id,
            $cuenta->id,
            $iniStr,
            $finStr
        );

        $rowsPeriodo = $this->consultarDiariosCuenta(
            (int) $cuenta->cuenta_contable_id,
            $cuenta->id,
            $iniStr,
            $finStr
        );

        $detallesGuardados = collect();
        $conciliacion = null;
        if ($conciliacionId) {
            $conciliacion = BancoConciliacion::find($conciliacionId);
            if ($conciliacion && (int) $conciliacion->cuenta_bancaria_id === (int) $cuenta->id) {
                $detallesGuardados = BancoConciliacionDetalle::where('conciliacion_id', $conciliacion->id)
                    ->whereNotNull('diario_id')
                    ->get()
                    ->keyBy('diario_id');
            }
        }

        // Anexar cheques de períodos anteriores marcados en_transito=true en la conciliación que se edita
        $idsPeriodo = $rowsPeriodo->pluck('diario_id')->all();
        $idsAnterioresEnConc = $detallesGuardados
            ->filter(fn ($d) => $d->en_transito && !in_array((int) $d->diario_id, $idsPeriodo, true))
            ->keys()
            ->map(fn ($id) => (int) $id)
            ->all();

        $rowsAnteriores = collect();
        if (!empty($idsAnterioresEnConc)) {
            $rowsAnteriores = $this->consultarDiariosCuenta(
                (int) $cuenta->cuenta_contable_id,
                $cuenta->id,
                $iniStr,
                $finStr,
                soloDiarioIds: $idsAnterioresEnConc
            )->filter(fn ($r) => $r['fecha_documento'] < $iniStr)->values();
        }

        $categorias = [
            'cheque' => ['count' => 0, 'total' => 0.0],
            'deposito' => ['count' => 0, 'total' => 0.0],
            'nota_credito' => ['count' => 0, 'total' => 0.0],
            'transferencia_ingreso' => ['count' => 0, 'total' => 0.0],
            'nota_debito' => ['count' => 0, 'total' => 0.0],
            'transferencia_egreso' => ['count' => 0, 'total' => 0.0],
            'cheque_anterior' => ['count' => 0, 'total' => 0.0],
        ];

        $movimientos = [];
        $totalDepositos = 0.0;
        $totalNotasCredito = 0.0;
        $totalOtrosIngresos = 0.0;
        $totalCheques = 0.0;
        $totalNotasDebito = 0.0;
        $totalOtrosEgresos = 0.0;
        $totalDepositosTransito = 0.0;
        $totalChequesTransito = 0.0;

        foreach ($rowsPeriodo->concat($rowsAnteriores) as $row) {
            $categoria = $this->conciliacionService->clasificarMovimiento(
                $row['tipo_poliza_codigo'],
                $row['cod_aux'],
                $row['debe'],
                $row['haber'],
                $row['fecha_documento'],
                $iniStr
            );

            $detalleGuardado = $detallesGuardados->get($row['diario_id']);
            $enTransito = $detalleGuardado
                ? (bool) $detalleGuardado->en_transito
                : ($categoria === 'cheque_anterior' ? true : false);

            $row['categoria'] = $categoria;
            $row['en_transito'] = $enTransito;
            $movimientos[] = $row;

            $categorias[$categoria]['count']++;
            $categorias[$categoria]['total'] = round($categorias[$categoria]['total'] + $row['monto'], 2);

            if ($categoria === 'cheque_anterior') {
                if ($enTransito) {
                    $totalChequesTransito += $row['haber'] > 0 ? $row['haber'] : $row['monto'];
                }
                continue;
            }

            switch ($categoria) {
                case 'deposito':
                    $totalDepositos += $row['debe'];
                    if ($enTransito) {
                        $totalDepositosTransito += $row['debe'];
                    }
                    break;
                case 'nota_credito':
                    $totalNotasCredito += $row['debe'];
                    if ($enTransito) {
                        $totalDepositosTransito += $row['debe'];
                    }
                    break;
                case 'transferencia_ingreso':
                    $totalOtrosIngresos += $row['debe'];
                    if ($enTransito) {
                        $totalDepositosTransito += $row['debe'];
                    }
                    break;
                case 'cheque':
                    $totalCheques += $row['haber'];
                    if ($enTransito) {
                        $totalChequesTransito += $row['haber'];
                    }
                    break;
                case 'nota_debito':
                    $totalNotasDebito += $row['haber'];
                    if ($enTransito) {
                        $totalChequesTransito += $row['haber'];
                    }
                    break;
                case 'transferencia_egreso':
                    $totalOtrosEgresos += $row['haber'];
                    if ($enTransito) {
                        $totalChequesTransito += $row['haber'];
                    }
                    break;
            }
        }

        $saldoBancoEfectivo = $saldoBanco !== null
            ? $saldoBanco
            : ($conciliacion ? (float) $conciliacion->saldo_banco : round($saldoInfo['saldo_inicial'] + $totalDepositos + $totalNotasCredito + $totalOtrosIngresos - $totalCheques - $totalNotasDebito - $totalOtrosEgresos, 2));

        $resumen = $this->conciliacionService->calcularResumenConciliacion(
            saldoLibrosInicial: $saldoInfo['saldo_inicial'],
            totalDepositos: $totalDepositos,
            totalNotasCredito: $totalNotasCredito,
            totalOtrosIngresos: $totalOtrosIngresos,
            totalCheques: $totalCheques,
            totalNotasDebito: $totalNotasDebito,
            totalOtrosEgresos: $totalOtrosEgresos,
            saldoBanco: $saldoBancoEfectivo,
            totalDepositosTransito: $totalDepositosTransito,
            totalChequesTransito: $totalChequesTransito,
            ajustes: $ajustes
        );

        return [
            'cuenta' => $cuenta,
            'fecha_inicio' => $iniStr,
            'fecha_fin' => $finStr,
            'conciliacion_id' => $conciliacion?->id,
            'saldo_inicial_info' => $saldoInfo,
            'saldo_libros_inicial' => $saldoInfo['saldo_inicial'],
            'movimientos' => $movimientos,
            'categorias' => $categorias,
            'resumen' => $resumen,
            'cuadre' => $resumen,
        ];
    }

    public function obtenerChequesAnteriores(int $cuentaBancoId, string $fechaInicio, ?int $conciliacionId = null): array
    {
        $cuenta = CtbBanco::with('banco', 'cuentaContable')->findOrFail($cuentaBancoId);
        if ($cuenta->estado !== 'activa') {
            throw new InvalidArgumentException('La cuenta bancaria seleccionada no está activa.');
        }
        $this->validarCuentaDetalle((int) $cuenta->cuenta_contable_id);

        $iniStr = Carbon::parse($fechaInicio)->toDateString();

        $todos = $this->consultarDiariosCuenta(
            (int) $cuenta->cuenta_contable_id,
            $cuenta->id,
            $iniStr,
            $iniStr,
            antesDeFechaInicio: true
        )->filter(function ($r) {
            $esCheque = $r['tipo_poliza_codigo'] === TiposPolizaBancaria::CHEQUE
                || strtoupper((string) ($r['cod_aux'] ?? '')) === TiposPolizaBancaria::COD_AUX_CHEQUES;
            return $esCheque && $r['haber'] > 0;
        })->values();

        // Determinar cuáles quedaron en tránsito en la conciliación actual (edición) o en la previa más reciente
        $conciliacionPreviaId = null;
        $enTransitoSet = [];

        if ($conciliacionId) {
            $ids = BancoConciliacionDetalle::where('conciliacion_id', $conciliacionId)
                ->where('en_transito', true)
                ->whereNotNull('diario_id')
                ->pluck('diario_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $enTransitoSet = array_flip($ids);
            $conciliacionPreviaId = $conciliacionId;
        } else {
            $previa = BancoConciliacion::where('cuenta_bancaria_id', $cuenta->id)
                ->where(function ($w) use ($iniStr) {
                    $w->whereDate('fecha_fin', '<', $iniStr)
                        ->orWhere(function ($w2) use ($iniStr) {
                            $w2->whereNull('fecha_fin')
                                ->whereDate('fecha_corte', '<', $iniStr);
                        });
                })
                ->orderByRaw('COALESCE(fecha_fin, fecha_corte) DESC')
                ->orderByDesc('id')
                ->first();

            if ($previa) {
                $conciliacionPreviaId = $previa->id;
                $ids = BancoConciliacionDetalle::where('conciliacion_id', $previa->id)
                    ->where('en_transito', true)
                    ->whereNotNull('diario_id')
                    ->pluck('diario_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                $enTransitoSet = array_flip($ids);
            }
        }

        $totalEnTransito = 0.0;
        $cantidadEnTransito = 0;

        $cheques = $todos->map(function ($r) use ($enTransitoSet, &$totalEnTransito, &$cantidadEnTransito) {
            $enTransito = isset($enTransitoSet[$r['diario_id']]);
            if ($enTransito) {
                $totalEnTransito += $r['haber'];
                $cantidadEnTransito++;
            }
            $r['categoria'] = 'cheque_anterior';
            $r['en_transito'] = $enTransito;
            return $r;
        })->values()->all();

        return [
            'cuenta_bancaria_id' => $cuenta->id,
            'fecha_inicio' => $iniStr,
            'conciliacion_previa_id' => $conciliacionPreviaId,
            'cheques' => $cheques,
            'total_en_transito' => round($totalEnTransito, 2),
            'cantidad_en_transito' => $cantidadEnTransito,
        ];
    }

    public function obtenerConciliacion(int $id): array
    {
        $conciliacion = BancoConciliacion::with([
            'cuentaBancaria.banco',
            'cuentaBancaria.moneda',
            'detalles',
            'usuario:id,name',
        ])->findOrFail($id);

        $resultado = [
            'conciliacion' => $conciliacion,
        ];

        if ($conciliacion->fecha_inicio && $conciliacion->fecha_fin) {
            $vista = $this->obtenerMovimientosConciliacion(
                (int) $conciliacion->cuenta_bancaria_id,
                $conciliacion->fecha_inicio->toDateString(),
                $conciliacion->fecha_fin->toDateString(),
                $conciliacion->id,
                (float) $conciliacion->saldo_banco,
                (float) $conciliacion->ajustes
            );
            $resultado['vista'] = $vista;
            $resultado['resumen'] = $vista['resumen'];
        }

        return $resultado;
    }

    public function vistaPreviaConciliacion(int $cuentaId, int $anio, int $mes, ?float $saldoBanco = null, float $ajustes = 0.0): array
    {
        $cuenta = CtbBanco::with('banco', 'cuentaContable', 'moneda')->findOrFail($cuentaId);
        $corte = Carbon::create($anio, $mes, 1)->endOfMonth()->toDateString();

        $movs = BancoMovimiento::where('cuenta_bancaria_id', $cuenta->id)
            ->where('estado', '!=', 'ANULADO')
            ->whereDate('fecha', '<=', $corte)
            ->orderBy('fecha')
            ->orderBy('id')
            ->get();

        $entradas = $movs->whereIn('tipo', ['DEPOSITO', 'NOTA_CREDITO', 'TRANSFERENCIA_ENTRADA']);
        $salidas = $movs->whereIn('tipo', ['CHEQUE', 'NOTA_DEBITO', 'TRANSFERENCIA_SALIDA']);

        $saldoLibros = round((float) $cuenta->saldo_inicial + (float) $entradas->sum('monto') - (float) $salidas->sum('monto'), 2);
        $depTransito = round((float) $entradas->where('conciliado', false)->sum('monto'), 2);
        $chqCirculacion = round((float) $salidas->where('conciliado', false)->sum('monto'), 2);

        $cuadre = $this->conciliacionService->calcularCuadre(
            $saldoLibros,
            $saldoBanco ?? $saldoLibros,
            $depTransito,
            $chqCirculacion,
            $ajustes
        );

        $conciliacionExistente = BancoConciliacion::where('cuenta_bancaria_id', $cuenta->id)
            ->where('anio', $anio)
            ->where('mes', $mes)
            ->first();

        return [
            'cuenta' => $cuenta,
            'anio' => $anio,
            'mes' => $mes,
            'fecha_corte' => $corte,
            'cuadre' => $cuadre,
            'conciliacion_existente' => $conciliacionExistente,
            'movimientos' => $movs,
        ];
    }

    public function guardarConciliacion(array $data, ?int $userId = null): array
    {
        if (!empty($data['fecha_inicio']) && !empty($data['fecha_fin'])) {
            return $this->guardarConciliacionRango($data, $userId);
        }

        $userId = $userId ?? Auth::id();
        $cuenta = CtbBanco::findOrFail((int) $data['cuenta_bancaria_id']);
        $anio = (int) $data['anio'];
        $mes = (int) $data['mes'];
        $inicioMes = Carbon::create($anio, $mes, 1)->toDateString();
        $corte = Carbon::create($anio, $mes, 1)->endOfMonth()->toDateString();

        $this->periodoService->asegurarPeriodoAbierto($corte, $cuenta->sucursal_id);

        return DB::transaction(function () use ($data, $cuenta, $anio, $mes, $inicioMes, $corte, $userId) {
            $ids = array_map('intval', $data['movimientos_conciliados'] ?? []);

            // Desmarcar movimientos previamente conciliados del corte que no estén seleccionados (regresan a EMITIDO y sin conciliacion_id)
            BancoMovimiento::where('cuenta_bancaria_id', $cuenta->id)
                ->where('estado', '!=', 'ANULADO')
                ->whereDate('fecha', '<=', $corte)
                ->where(fn ($w) => $w->where('conciliado', true)->orWhereNotNull('conciliacion_id')->orWhere('estado', 'COBRADO_CONCILIADO'))
                ->when(!empty($ids), fn ($q) => $q->whereNotIn('id', $ids))
                ->update([
                    'conciliado' => false,
                    'estado' => 'EMITIDO',
                    'conciliacion_id' => null,
                ]);

            $movs = BancoMovimiento::where('cuenta_bancaria_id', $cuenta->id)
                ->where('estado', '!=', 'ANULADO')
                ->whereDate('fecha', '<=', $corte)
                ->get();

            $entradas = $movs->whereIn('tipo', ['DEPOSITO', 'NOTA_CREDITO', 'TRANSFERENCIA_ENTRADA']);
            $salidas = $movs->whereIn('tipo', ['CHEQUE', 'NOTA_DEBITO', 'TRANSFERENCIA_SALIDA']);

            // Calcular con el nuevo set de marcados en memoria
            $marcadosSet = array_flip($ids);
            $saldoLibros = round((float) $cuenta->saldo_inicial + (float) $entradas->sum('monto') - (float) $salidas->sum('monto'), 2);
            $depTransito = round((float) $entradas->filter(fn ($m) => !isset($marcadosSet[$m->id]))->sum('monto'), 2);
            $chqCirculacion = round((float) $salidas->filter(fn ($m) => !isset($marcadosSet[$m->id]))->sum('monto'), 2);

            $cuadre = $this->conciliacionService->calcularCuadre(
                $saldoLibros,
                (float) $data['saldo_banco'],
                $depTransito,
                $chqCirculacion,
                (float) ($data['ajustes'] ?? 0)
            );

            $conciliacion = BancoConciliacion::updateOrCreate(
                [
                    'cuenta_bancaria_id' => $cuenta->id,
                    'anio' => $anio,
                    'mes' => $mes,
                ],
                [
                    'fecha_corte' => $corte,
                    'fecha_inicio' => $inicioMes,
                    'fecha_fin' => $corte,
                    'saldo_libros_inicial' => round((float) $cuenta->saldo_inicial, 2),
                    'saldo_libros_final' => $cuadre['saldo_libros'],
                    'saldo_libros' => $cuadre['saldo_libros'],
                    'saldo_banco' => $cuadre['saldo_banco'],
                    'depositos_transito' => $cuadre['depositos_transito'],
                    'cheques_circulacion' => $cuadre['cheques_circulacion'],
                    'ajustes' => $cuadre['ajustes'],
                    'diferencia' => $cuadre['diferencia'],
                    'estado' => $cuadre['cuadra'] ? 'CONCILIADA' : 'BORRADOR',
                    'observaciones' => $data['observaciones'] ?? null,
                    'usuario_id' => $userId,
                ]
            );

            // Sincronizar banco_conciliacion_detalles para trazabilidad / arrastre
            BancoConciliacionDetalle::where('conciliacion_id', $conciliacion->id)->delete();
            foreach ($movs as $m) {
                BancoConciliacionDetalle::create([
                    'conciliacion_id' => $conciliacion->id,
                    'diario_id' => $m->diario_id,
                    'banco_movimiento_id' => $m->id,
                    'en_transito' => !isset($marcadosSet[$m->id]),
                ]);
            }

            if (!empty($ids)) {
                BancoMovimiento::where('cuenta_bancaria_id', $cuenta->id)
                    ->where('estado', '!=', 'ANULADO')
                    ->whereIn('id', $ids)
                    ->update([
                        'conciliado' => true,
                        'estado' => 'COBRADO_CONCILIADO',
                        'conciliacion_id' => $conciliacion->id,
                    ]);
            }

            AuditoriaService::log(
                modulo: 'bancos',
                accion: 'conciliar',
                tabla: 'banco_conciliaciones',
                registroId: (string) $conciliacion->id,
                datosNuevos: $conciliacion->toArray(),
                descripcion: "Conciliación {$mes}/{$anio} cuenta {$cuenta->numero_cuenta}: {$conciliacion->estado} (Dif: Q{$cuadre['diferencia']})"
            );

            return [
                'conciliacion' => $conciliacion,
                'cuadre' => $cuadre,
                'resumen' => $cuadre,
            ];
        });
    }

    private function guardarConciliacionRango(array $data, ?int $userId = null): array
    {
        $userId = $userId ?? Auth::id();
        $fechaInicio = Carbon::parse($data['fecha_inicio'])->toDateString();
        $fechaFin = Carbon::parse($data['fecha_fin'])->toDateString();
        $cuenta = $this->validarCuentaYRangoConciliacion((int) $data['cuenta_bancaria_id'], $fechaInicio, $fechaFin);

        $this->periodoService->asegurarPeriodoAbierto($fechaFin, $cuenta->sucursal_id);

        $conciliacionId = !empty($data['conciliacion_id']) ? (int) $data['conciliacion_id'] : null;

        // Determinar mapa de en_transito por diario_id
        $mapaTransito = [];
        $bancoMovMap = [];
        if (!empty($data['detalles'])) {
            foreach ($data['detalles'] as $det) {
                $dId = (int) $det['diario_id'];
                $mapaTransito[$dId] = (bool) $det['en_transito'];
                if (!empty($det['banco_movimiento_id'])) {
                    $bancoMovMap[$dId] = (int) $det['banco_movimiento_id'];
                }
            }
        } elseif (array_key_exists('diarios_en_transito', $data)) {
            foreach ($data['diarios_en_transito'] ?? [] as $dId) {
                $mapaTransito[(int) $dId] = true;
            }
        }

        // Recalcular saldo inicial y movimientos del período en servidor
        $saldoInfo = $this->saldoBancoService->calcularSaldoInicial(
            (int) $cuenta->cuenta_contable_id,
            $cuenta->id,
            $fechaInicio,
            $fechaFin
        );

        $rowsPeriodo = $this->consultarDiariosCuenta(
            (int) $cuenta->cuenta_contable_id,
            $cuenta->id,
            $fechaInicio,
            $fechaFin
        );

        // Cheques anteriores explícitamente enviados en detalles o diarios_en_transito
        $idsPeriodo = $rowsPeriodo->pluck('diario_id')->all();
        $idsAnterioresSolicitados = array_values(array_filter(
            array_keys($mapaTransito),
            fn ($dId) => !in_array($dId, $idsPeriodo, true)
        ));

        $rowsAnteriores = collect();
        if (!empty($idsAnterioresSolicitados)) {
            $rowsAnteriores = $this->consultarDiariosCuenta(
                (int) $cuenta->cuenta_contable_id,
                $cuenta->id,
                $fechaInicio,
                $fechaFin,
                soloDiarioIds: $idsAnterioresSolicitados
            )->filter(fn ($r) => $r['fecha_documento'] < $fechaInicio)->values();
        }

        $totalDepositos = 0.0;
        $totalNotasCredito = 0.0;
        $totalOtrosIngresos = 0.0;
        $totalCheques = 0.0;
        $totalNotasDebito = 0.0;
        $totalOtrosEgresos = 0.0;
        $totalDepositosTransito = 0.0;
        $totalChequesTransito = 0.0;

        $detallesPersistir = [];
        $movsConciliadosIds = [];
        $movsEnTransitoIds = [];

        foreach ($rowsPeriodo->concat($rowsAnteriores) as $row) {
            $dId = $row['diario_id'];
            $categoria = $this->conciliacionService->clasificarMovimiento(
                $row['tipo_poliza_codigo'],
                $row['cod_aux'],
                $row['debe'],
                $row['haber'],
                $row['fecha_documento'],
                $fechaInicio
            );

            $enTransito = (bool) ($mapaTransito[$dId] ?? false);
            $bmId = $row['banco_movimiento_id'] ?? ($bancoMovMap[$dId] ?? null);

            $detallesPersistir[] = [
                'diario_id' => $dId,
                'banco_movimiento_id' => $bmId,
                'en_transito' => $enTransito,
            ];

            if ($bmId) {
                if ($enTransito) {
                    $movsEnTransitoIds[] = (int) $bmId;
                } else {
                    $movsConciliadosIds[] = (int) $bmId;
                }
            }

            if ($categoria === 'cheque_anterior') {
                if ($enTransito) {
                    $totalChequesTransito += $row['haber'] > 0 ? $row['haber'] : $row['monto'];
                }
                continue;
            }

            switch ($categoria) {
                case 'deposito':
                    $totalDepositos += $row['debe'];
                    if ($enTransito) {
                        $totalDepositosTransito += $row['debe'];
                    }
                    break;
                case 'nota_credito':
                    $totalNotasCredito += $row['debe'];
                    if ($enTransito) {
                        $totalDepositosTransito += $row['debe'];
                    }
                    break;
                case 'transferencia_ingreso':
                    $totalOtrosIngresos += $row['debe'];
                    if ($enTransito) {
                        $totalDepositosTransito += $row['debe'];
                    }
                    break;
                case 'cheque':
                    $totalCheques += $row['haber'];
                    if ($enTransito) {
                        $totalChequesTransito += $row['haber'];
                    }
                    break;
                case 'nota_debito':
                    $totalNotasDebito += $row['haber'];
                    if ($enTransito) {
                        $totalChequesTransito += $row['haber'];
                    }
                    break;
                case 'transferencia_egreso':
                    $totalOtrosEgresos += $row['haber'];
                    if ($enTransito) {
                        $totalChequesTransito += $row['haber'];
                    }
                    break;
            }
        }

        $resumen = $this->conciliacionService->calcularResumenConciliacion(
            saldoLibrosInicial: $saldoInfo['saldo_inicial'],
            totalDepositos: $totalDepositos,
            totalNotasCredito: $totalNotasCredito,
            totalOtrosIngresos: $totalOtrosIngresos,
            totalCheques: $totalCheques,
            totalNotasDebito: $totalNotasDebito,
            totalOtrosEgresos: $totalOtrosEgresos,
            saldoBanco: (float) $data['saldo_banco'],
            totalDepositosTransito: $totalDepositosTransito,
            totalChequesTransito: $totalChequesTransito,
            ajustes: (float) ($data['ajustes'] ?? 0)
        );

        $estadoSolicitado = $data['estado'] ?? null;
        if (in_array($estadoSolicitado, ['CERRADA', 'CONCILIADA'], true) && !$resumen['cuadra']) {
            throw new InvalidArgumentException(
                sprintf('No se puede cerrar la conciliación mientras exista una diferencia distinta de Q0.00 (diferencia actual: Q%s).', number_format($resumen['diferencia'], 2, '.', ''))
            );
        }
        $estadoFinal = $estadoSolicitado ?: ($resumen['cuadra'] ? 'CERRADA' : 'BORRADOR');

        $finCarbon = Carbon::parse($fechaFin);

        return DB::transaction(function () use (
            $data,
            $cuenta,
            $conciliacionId,
            $fechaInicio,
            $fechaFin,
            $finCarbon,
            $resumen,
            $estadoFinal,
            $detallesPersistir,
            $movsConciliadosIds,
            $movsEnTransitoIds,
            $userId
        ) {
            $payload = [
                'cuenta_bancaria_id' => $cuenta->id,
                'anio' => $finCarbon->year,
                'mes' => $finCarbon->month,
                'fecha_corte' => $fechaFin,
                'fecha_inicio' => $fechaInicio,
                'fecha_fin' => $fechaFin,
                'saldo_libros_inicial' => $resumen['saldo_libros_inicial'],
                'saldo_libros_final' => $resumen['saldo_libros_final'],
                'saldo_libros' => $resumen['saldo_libros_final'],
                'saldo_banco' => $resumen['saldo_banco'],
                'depositos_transito' => $resumen['total_depositos_transito'],
                'cheques_circulacion' => $resumen['total_cheques_transito'],
                'ajustes' => $resumen['ajustes'],
                'diferencia' => $resumen['diferencia'],
                'estado' => $estadoFinal,
                'observaciones' => $data['observaciones'] ?? null,
                'usuario_id' => $userId,
            ];

            if ($conciliacionId) {
                $conciliacion = BancoConciliacion::findOrFail($conciliacionId);
                $conciliacion->update($payload);
            } else {
                $conciliacion = BancoConciliacion::updateOrCreate(
                    [
                        'cuenta_bancaria_id' => $cuenta->id,
                        'anio' => $finCarbon->year,
                        'mes' => $finCarbon->month,
                    ],
                    $payload
                );
            }

            BancoConciliacionDetalle::where('conciliacion_id', $conciliacion->id)->delete();
            foreach ($detallesPersistir as $det) {
                BancoConciliacionDetalle::create([
                    'conciliacion_id' => $conciliacion->id,
                    'diario_id' => $det['diario_id'],
                    'banco_movimiento_id' => $det['banco_movimiento_id'],
                    'en_transito' => $det['en_transito'],
                ]);
            }

            if (!empty($movsEnTransitoIds)) {
                BancoMovimiento::where('cuenta_bancaria_id', $cuenta->id)
                    ->where('estado', '!=', 'ANULADO')
                    ->whereIn('id', $movsEnTransitoIds)
                    ->update([
                        'conciliado' => false,
                        'estado' => 'EMITIDO',
                        'conciliacion_id' => null,
                    ]);
            }

            if (!empty($movsConciliadosIds)) {
                BancoMovimiento::where('cuenta_bancaria_id', $cuenta->id)
                    ->where('estado', '!=', 'ANULADO')
                    ->whereIn('id', $movsConciliadosIds)
                    ->update([
                        'conciliado' => true,
                        'estado' => 'COBRADO_CONCILIADO',
                        'conciliacion_id' => $conciliacion->id,
                    ]);
            }

            AuditoriaService::log(
                modulo: 'bancos',
                accion: 'conciliar',
                tabla: 'banco_conciliaciones',
                registroId: (string) $conciliacion->id,
                datosNuevos: $conciliacion->toArray(),
                descripcion: "Conciliación {$fechaInicio} al {$fechaFin} cuenta {$cuenta->numero_cuenta}: {$conciliacion->estado} (Dif: Q{$resumen['diferencia']})"
            );

            return [
                'conciliacion' => $conciliacion->fresh(['detalles', 'cuentaBancaria']),
                'cuadre' => $resumen,
                'resumen' => $resumen,
            ];
        });
    }

    // ==================== 6. REPORTES BANCARIOS (FASE 5: LIBRO BANCOS, RESUMEN SALDOS, CONCILIACIÓN) ====================

    public function generarLibroBancos(int $cuentaBancoId, string $fechaInicio, string $fechaFin): array
    {
        $cuenta = CtbBanco::with('banco', 'cuentaContable', 'moneda', 'sucursal')->findOrFail($cuentaBancoId);
        if (!$cuenta->cuenta_contable_id) {
            throw new InvalidArgumentException('La cuenta bancaria no tiene una cuenta contable de detalle asociada.');
        }
        $this->validarCuentaDetalle((int) $cuenta->cuenta_contable_id);

        $iniStr = Carbon::parse($fechaInicio)->toDateString();
        $finStr = Carbon::parse($fechaFin)->toDateString();
        if ($iniStr > $finStr) {
            throw new InvalidArgumentException('La fecha de inicio no puede ser mayor que la fecha fin.');
        }

        $saldoInfo = $this->saldoBancoService->calcularSaldoInicial(
            (int) $cuenta->cuenta_contable_id,
            $cuenta->id,
            $iniStr,
            $finStr
        );

        $rows = $this->consultarDiariosCuenta(
            (int) $cuenta->cuenta_contable_id,
            $cuenta->id,
            $iniStr,
            $finStr
        );

        $saldoCorrido = round((float) $saldoInfo['saldo_inicial'], 2);
        $totalDebe = 0.0;
        $totalHaber = 0.0;
        $movimientos = [];

        foreach ($rows as $row) {
            $debe = round((float) $row['debe'], 2);
            $haber = round((float) $row['haber'], 2);
            $saldoCorrido = round($saldoCorrido + $debe - $haber, 2);
            $totalDebe = round($totalDebe + $debe, 2);
            $totalHaber = round($totalHaber + $haber, 2);

            $destinoBeneficiario = trim((string) ($row['beneficiario'] ?: ($row['destino'] ?: $row['glosa'])));

            $movimientos[] = [
                'diario_id' => $row['diario_id'],
                'banco_movimiento_id' => $row['banco_movimiento_id'],
                'fecha' => $row['fecha_documento'],
                'fecha_fmt' => Carbon::parse($row['fecha_documento'])->format('d/m/Y'),
                'partida' => (string) $row['numero_comprobante'],
                'destino_beneficiario' => $destinoBeneficiario !== '' ? $destinoBeneficiario : '—',
                'numero_documento' => (string) $row['numero_documento'],
                'glosa' => (string) $row['glosa'],
                'tipo_poliza_codigo' => (string) $row['tipo_poliza_codigo'],
                'debe' => $debe,
                'haber' => $haber,
                'saldo' => $saldoCorrido,
            ];
        }

        $saldoFinal = round((float) $saldoInfo['saldo_inicial'] + $totalDebe - $totalHaber, 2);

        return [
            'cuenta' => $cuenta,
            'fecha_inicio' => $iniStr,
            'fecha_fin' => $finStr,
            'saldo_inicial_info' => $saldoInfo,
            'saldo_inicial' => round((float) $saldoInfo['saldo_inicial'], 2),
            'movimientos' => $movimientos,
            'total_debe' => $totalDebe,
            'total_haber' => $totalHaber,
            'saldo_final' => $saldoFinal,
        ];
    }

    public function generarResumenSaldos(string $fechaCorte, ?string $fechaInicio = null, ?int $sucursalId = null): array
    {
        $corteStr = Carbon::parse($fechaCorte)->toDateString();
        $iniStr = $fechaInicio
            ? Carbon::parse($fechaInicio)->toDateString()
            : Carbon::parse($corteStr)->startOfMonth()->toDateString();

        if ($iniStr > $corteStr) {
            throw new InvalidArgumentException('La fecha de inicio no puede ser mayor que la fecha de corte.');
        }

        $idApertura = TiposPolizaBancaria::idApertura();

        $cuentasQ = CtbBanco::with('banco', 'cuentaContable', 'moneda', 'sucursal')
            ->where('estado', 'activa')
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->orderBy('nombre_banco')
            ->orderBy('numero_cuenta')
            ->get();

        $cuentasData = [];
        $totalSaldoInicial = 0.0;
        $totalDebitos = 0.0;
        $totalCreditos = 0.0;
        $totalSaldoFinal = 0.0;

        foreach ($cuentasQ as $cta) {
            if (!$cta->cuenta_contable_id) {
                continue;
            }

            $saldoInfo = $this->saldoBancoService->calcularSaldoInicial(
                (int) $cta->cuenta_contable_id,
                $cta->id,
                $iniStr,
                $corteStr
            );

            $movQ = DB::table('ctb_movimientos')
                ->join('ctb_diario', 'ctb_diario.id', '=', 'ctb_movimientos.diario_id')
                ->where('ctb_movimientos.cuenta_contable_id', (int) $cta->cuenta_contable_id)
                ->whereNull('ctb_diario.deleted_at')
                ->where('ctb_diario.estado', '!=', 'anulado')
                ->whereDate('ctb_diario.fecha_documento', '>=', $iniStr)
                ->whereDate('ctb_diario.fecha_documento', '<=', $corteStr);

            if ($idApertura) {
                $movQ->where('ctb_diario.tipo_poliza_id', '!=', $idApertura);
            }

            $sumRow = $movQ
                ->selectRaw('COALESCE(SUM(ctb_movimientos.debe), 0) as d, COALESCE(SUM(ctb_movimientos.haber), 0) as h')
                ->first();

            $saldoInicial = round((float) $saldoInfo['saldo_inicial'], 2);
            $debitos = round((float) ($sumRow->d ?? 0), 2);
            $creditos = round((float) ($sumRow->h ?? 0), 2);
            $saldoFinal = round($saldoInicial + $debitos - $creditos, 2);

            $totalSaldoInicial = round($totalSaldoInicial + $saldoInicial, 2);
            $totalDebitos = round($totalDebitos + $debitos, 2);
            $totalCreditos = round($totalCreditos + $creditos, 2);
            $totalSaldoFinal = round($totalSaldoFinal + $saldoFinal, 2);

            $cuentasData[] = [
                'cuenta_bancaria_id' => $cta->id,
                'banco' => $cta->nombre_banco ?: ($cta->banco?->nombre ?? 'Banco'),
                'numero_cuenta' => (string) $cta->numero_cuenta,
                'tipo_cuenta' => (string) ($cta->tipo_cuenta ?? ''),
                'cuenta_contable' => $cta->cuentaContable
                    ? "{$cta->cuentaContable->codigo_cuenta} - {$cta->cuentaContable->nombre_cuenta}"
                    : '—',
                'cuenta_contable_codigo' => (string) ($cta->cuentaContable?->codigo_cuenta ?? ''),
                'moneda' => (string) ($cta->moneda?->codigo ?? 'GTQ'),
                'moneda_simbolo' => (string) ($cta->moneda?->simbolo ?? 'Q'),
                'sucursal' => (string) ($cta->sucursal?->nombre ?? ''),
                'saldo_inicial' => $saldoInicial,
                'nivel_saldo_inicial' => $saldoInfo['nivel_usado'],
                'debitos' => $debitos,
                'creditos' => $creditos,
                'saldo_final' => $saldoFinal,
            ];
        }

        return [
            'fecha_inicio' => $iniStr,
            'fecha_corte' => $corteStr,
            'cuentas' => $cuentasData,
            'totales' => [
                'cantidad_cuentas' => count($cuentasData),
                'saldo_inicial' => $totalSaldoInicial,
                'debitos' => $totalDebitos,
                'creditos' => $totalCreditos,
                'saldo_final' => $totalSaldoFinal,
            ],
        ];
    }

    public function construirDatosReporteConciliacion(int $conciliacionId): array
    {
        $conciliacion = BancoConciliacion::with([
            'cuentaBancaria.banco',
            'cuentaBancaria.cuentaContable',
            'cuentaBancaria.moneda',
            'usuario:id,name',
        ])->findOrFail($conciliacionId);

        $cuenta = $conciliacion->cuentaBancaria;
        $fechaFin = $conciliacion->fecha_fin?->toDateString()
            ?? ($conciliacion->fecha_corte?->toDateString() ?? now()->toDateString());
        $fechaInicio = $conciliacion->fecha_inicio?->toDateString()
            ?? Carbon::create((int) ($conciliacion->anio ?: Carbon::parse($fechaFin)->year), (int) ($conciliacion->mes ?: Carbon::parse($fechaFin)->month), 1)->toDateString();

        $tieneDetallesDiario = BancoConciliacionDetalle::where('conciliacion_id', $conciliacion->id)
            ->whereNotNull('diario_id')
            ->exists();

        $chequesTransito = [];
        $depositosTransito = [];
        $chequesAnterioresTransito = [];
        $movimientosConciliados = [];
        $todosMovimientos = [];

        if ($tieneDetallesDiario && $cuenta->cuenta_contable_id) {
            $vista = $this->obtenerMovimientosConciliacion(
                (int) $cuenta->id,
                $fechaInicio,
                $fechaFin,
                $conciliacion->id,
                (float) $conciliacion->saldo_banco,
                (float) $conciliacion->ajustes
            );

            $resumen = $vista['resumen'];
            foreach ($vista['movimientos'] as $row) {
                $item = [
                    'fecha' => Carbon::parse($row['fecha_documento'])->format('d/m/Y'),
                    'tipo' => strtoupper(str_replace('_', ' ', (string) $row['categoria'])),
                    'categoria' => $row['categoria'],
                    'numero_documento' => (string) $row['numero_documento'],
                    'numero_comprobante' => (string) $row['numero_comprobante'],
                    'beneficiario' => (string) ($row['beneficiario'] ?: ($row['destino'] ?: '')),
                    'concepto' => (string) $row['glosa'],
                    'debe' => round((float) $row['debe'], 2),
                    'haber' => round((float) $row['haber'], 2),
                    'monto' => round((float) $row['monto'], 2),
                    'en_transito' => (bool) $row['en_transito'],
                    'estado_etiqueta' => $row['en_transito'] ? 'En Tránsito' : 'Conciliado',
                ];

                $todosMovimientos[] = $item;

                if ($row['categoria'] === 'cheque_anterior' && $row['en_transito']) {
                    $item['seccion'] = 'Cheque Período Anterior';
                    $chequesAnterioresTransito[] = $item;
                } elseif (in_array($row['categoria'], ['deposito', 'nota_credito', 'transferencia_ingreso'], true) && $row['en_transito']) {
                    $item['seccion'] = 'Depósito en Tránsito';
                    $depositosTransito[] = $item;
                } elseif (in_array($row['categoria'], ['cheque', 'nota_debito', 'transferencia_egreso'], true) && $row['en_transito']) {
                    $item['seccion'] = 'Cheque / Débito en Tránsito';
                    $chequesTransito[] = $item;
                } else {
                    $item['seccion'] = 'Conciliado';
                    $movimientosConciliados[] = $item;
                }
            }
        } else {
            // Compatibilidad con conciliaciones legacy basadas solo en banco_movimientos
            $movs = BancoMovimiento::where('cuenta_bancaria_id', $cuenta->id)
                ->where('estado', '!=', 'ANULADO')
                ->whereDate('fecha', '<=', $fechaFin)
                ->orderBy('fecha')
                ->orderBy('id')
                ->get();

            $tiposIngreso = ['DEPOSITO', 'NOTA_CREDITO', 'TRANSFERENCIA_ENTRADA'];
            $totalIngresos = 0.0;
            $totalEgresos = 0.0;

            foreach ($movs as $m) {
                $esIngreso = in_array($m->tipo, $tiposIngreso, true);
                $fechaMov = Carbon::parse($m->fecha)->toDateString();
                $monto = round((float) $m->monto, 2);

                if ($fechaMov >= $fechaInicio) {
                    if ($esIngreso) {
                        $totalIngresos += $monto;
                    } else {
                        $totalEgresos += $monto;
                    }
                }

                $item = [
                    'fecha' => Carbon::parse($m->fecha)->format('d/m/Y'),
                    'tipo' => str_replace('_', ' ', (string) $m->tipo),
                    'categoria' => strtolower((string) $m->tipo),
                    'numero_documento' => (string) $m->numero_documento,
                    'numero_comprobante' => '',
                    'beneficiario' => (string) ($m->beneficiario ?? ''),
                    'concepto' => (string) $m->concepto,
                    'debe' => $esIngreso ? $monto : 0.0,
                    'haber' => $esIngreso ? 0.0 : $monto,
                    'monto' => $monto,
                    'en_transito' => !$m->conciliado,
                    'estado_etiqueta' => $m->conciliado ? 'Conciliado' : 'En Tránsito',
                ];

                $todosMovimientos[] = $item;

                if (!$m->conciliado && !$esIngreso && $fechaMov < $fechaInicio) {
                    $item['seccion'] = 'Cheque Período Anterior';
                    $chequesAnterioresTransito[] = $item;
                } elseif (!$m->conciliado && $esIngreso) {
                    $item['seccion'] = 'Depósito en Tránsito';
                    $depositosTransito[] = $item;
                } elseif (!$m->conciliado && !$esIngreso) {
                    $item['seccion'] = 'Cheque / Débito en Tránsito';
                    $chequesTransito[] = $item;
                } else {
                    $item['seccion'] = 'Conciliado';
                    $movimientosConciliados[] = $item;
                }
            }

            $saldoLibrosFinal = round((float) ($conciliacion->saldo_libros_final ?: $conciliacion->saldo_libros), 2);
            $saldoLibrosInicial = round((float) ($conciliacion->saldo_libros_inicial ?: ($saldoLibrosFinal - $totalIngresos + $totalEgresos)), 2);
            $saldoBancoAjustado = round(
                (float) $conciliacion->saldo_banco
                + (float) $conciliacion->depositos_transito
                - (float) $conciliacion->cheques_circulacion
                + (float) $conciliacion->ajustes,
                2
            );

            $resumen = [
                'saldo_libros_inicial' => $saldoLibrosInicial,
                'total_ingresos' => round($totalIngresos, 2),
                'total_egresos' => round($totalEgresos, 2),
                'saldo_libros_final' => $saldoLibrosFinal,
                'saldo_banco' => round((float) $conciliacion->saldo_banco, 2),
                'total_depositos_transito' => round((float) $conciliacion->depositos_transito, 2),
                'total_cheques_transito' => round((float) $conciliacion->cheques_circulacion, 2),
                'ajustes' => round((float) $conciliacion->ajustes, 2),
                'saldo_conciliado' => $saldoBancoAjustado,
                'diferencia' => round((float) $conciliacion->diferencia, 2),
                'cuadra' => abs((float) $conciliacion->diferencia) < 0.009,
            ];
        }

        return [
            'conciliacion' => $conciliacion,
            'cuenta' => $cuenta,
            'fecha_inicio' => $fechaInicio,
            'fecha_fin' => $fechaFin,
            'resumen' => $resumen,
            'cheques_transito' => $chequesTransito,
            'depositos_transito' => $depositosTransito,
            'cheques_anteriores_transito' => $chequesAnterioresTransito,
            'movimientos_conciliados' => $movimientosConciliados,
            'todos_movimientos' => $todosMovimientos,
            'subtotales' => [
                'cheques_transito' => round(array_sum(array_column($chequesTransito, 'monto')), 2),
                'depositos_transito' => round(array_sum(array_column($depositosTransito, 'monto')), 2),
                'cheques_anteriores_transito' => round(array_sum(array_column($chequesAnterioresTransito, 'monto')), 2),
            ],
        ];
    }

    // ==================== HELPERS CONTABLES INTERNOS ====================

    private function codigoPolizaParaTipoMovimiento(string $tipo): string
    {
        return match ($tipo) {
            'CHEQUE' => TiposPolizaBancaria::CHEQUE,
            'DEPOSITO' => TiposPolizaBancaria::DEPOSITO,
            'NOTA_CREDITO' => TiposPolizaBancaria::NOTA_CREDITO,
            'NOTA_DEBITO' => TiposPolizaBancaria::NOTA_DEBITO,
            'TRANSFERENCIA_SALIDA' => TiposPolizaBancaria::TRANSFERENCIA,
            default => throw new InvalidArgumentException("Tipo de movimiento bancario no soportado: {$tipo}"),
        };
    }

    private function buscarEspejoTransferencia(BancoMovimiento $mov): ?BancoMovimiento
    {
        if ($mov->diario_id) {
            $porDiario = BancoMovimiento::where('diario_id', $mov->diario_id)
                ->where('tipo', 'TRANSFERENCIA_ENTRADA')
                ->first();
            if ($porDiario) {
                return $porDiario;
            }
        }

        if ($mov->cuenta_destino_id) {
            return BancoMovimiento::where('cuenta_bancaria_id', $mov->cuenta_destino_id)
                ->where('tipo', 'TRANSFERENCIA_ENTRADA')
                ->where('numero_documento', $mov->numero_documento)
                ->first();
        }

        return null;
    }

    /**
     * Validación estricta para DEPOSITO, NOTA_CREDITO, NOTA_DEBITO y TRANSFERENCIA_SALIDA.
     * Soporta tanto póliza completa (>= 2 líneas balanceadas con la cuenta bancaria en el lado esperado)
     * como contrapartida automática (multi-línea o single-line).
     *
     * @return array{
     *   tipo: string,
     *   tipo_poliza_codigo: string,
     *   numero_documento: string,
     *   fecha: string,
     *   fecha_contable: string,
     *   beneficiario: string|null,
     *   destino: string|null,
     *   concepto: string,
     *   cantidad_letras: string,
     *   monto: float,
     *   cuenta_destino: CtbBanco|null,
     *   lineas_detalle: array<int, array<string, mixed>>,
     *   lineas_poliza: array<int, array<string, mixed>>,
     *   es_salida: bool
     * }
     */
    public function validarMovimientoNoChequePayload(
        array $data,
        CtbBanco $cuenta,
        ?BancoMovimiento $existente = null
    ): array {
        $tipo = $existente ? $existente->tipo : (string) ($data['tipo'] ?? '');

        if ($tipo === 'TRANSFERENCIA_ENTRADA') {
            throw new InvalidArgumentException('Las transferencias de entrada se administran desde el movimiento de salida origen.');
        }

        if (!in_array($tipo, ['DEPOSITO', 'NOTA_CREDITO', 'NOTA_DEBITO', 'TRANSFERENCIA_SALIDA'], true)) {
            throw new InvalidArgumentException("Tipo de movimiento bancario no permitido para esta operación: {$tipo}");
        }

        $fecha = trim((string) ($data['fecha'] ?? ($existente?->fecha?->toDateString() ?? '')));
        if ($fecha === '') {
            throw new InvalidArgumentException('La fecha del documento es obligatoria.');
        }

        $fechaContable = trim((string) ($data['fecha_contable'] ?? ($existente?->fecha_contable?->toDateString() ?? $fecha)));
        if ($fechaContable === '') {
            $fechaContable = $fecha;
        }

        $this->periodoService->asegurarPeriodoAbierto($fechaContable, $cuenta->sucursal_id);

        $numDoc = trim((string) ($data['numero_documento'] ?? ($existente?->numero_documento ?? '')));
        if ($numDoc === '' || strtoupper($numDoc) === 'X') {
            throw new InvalidArgumentException('El número de documento es obligatorio y no puede ser "X".');
        }

        $monto = round((float) ($data['monto'] ?? ($existente?->monto ?? 0)), 2);
        if ($monto <= 0) {
            throw new InvalidArgumentException('El monto del movimiento debe ser mayor a Q0.00.');
        }

        $concepto = trim((string) ($data['concepto'] ?? ($existente?->concepto ?? '')));
        if ($concepto === '') {
            throw new InvalidArgumentException('La glosa / concepto es obligatoria.');
        }

        $beneficiario = array_key_exists('beneficiario', $data)
            ? (trim((string) ($data['beneficiario'] ?? '')) !== '' ? trim((string) $data['beneficiario']) : null)
            : $existente?->beneficiario;

        // Permite limpiar destino a null enviando "" o null en edición
        $destino = array_key_exists('destino', $data)
            ? (trim((string) ($data['destino'] ?? '')) !== '' ? trim((string) $data['destino']) : null)
            : $existente?->destino;

        $esSalida = in_array($tipo, ['NOTA_DEBITO', 'TRANSFERENCIA_SALIDA'], true);
        $fuenteFondoCabecera = array_key_exists('fuente_fondo_id', $data)
            ? (!empty($data['fuente_fondo_id']) ? (int) $data['fuente_fondo_id'] : null)
            : $existente?->fuente_fondo_id;
        $proveedorId = array_key_exists('proveedor_id', $data)
            ? (!empty($data['proveedor_id']) ? (int) $data['proveedor_id'] : null)
            : $existente?->proveedor_id;

        $cuentaDestino = null;
        if ($tipo === 'TRANSFERENCIA_SALIDA') {
            $destinoId = (int) ($data['cuenta_destino_id'] ?? ($existente?->cuenta_destino_id ?? 0));
            if ($destinoId <= 0) {
                throw new InvalidArgumentException('Debe seleccionar la cuenta bancaria destino para la transferencia.');
            }
            if ($destinoId === (int) $cuenta->id) {
                throw new InvalidArgumentException('La cuenta destino debe ser diferente a la cuenta origen.');
            }
            $cuentaDestino = CtbBanco::with('cuentaContable')->findOrFail($destinoId);
            if ($cuentaDestino->estado !== 'activa') {
                throw new InvalidArgumentException('La cuenta bancaria destino no está activa.');
            }
        }

        $detalles = $data['detalles'] ?? [];
        $lineasDetalle = [];
        $lineasPoliza = [];

        if (!empty($detalles)) {
            $sumDebe = 0.0;
            $sumHaber = 0.0;
            $bancoEnLadoEsperado = 0.0;

            foreach ($detalles as $d) {
                $cuentaLineaId = (int) ($d['cuenta_contable_id'] ?? 0);
                if ($cuentaLineaId <= 0) {
                    throw new InvalidArgumentException('Todas las líneas contables requieren una cuenta de detalle.');
                }
                $this->validarCuentaDetalle($cuentaLineaId);

                $debe = round((float) ($d['debe'] ?? 0), 2);
                $haber = round((float) ($d['haber'] ?? 0), 2);

                if ($debe > 0 && $haber > 0) {
                    throw new InvalidArgumentException('Una línea contable no puede tener monto en DEBE y HABER simultáneamente.');
                }
                if ($debe <= 0 && $haber <= 0) {
                    throw new InvalidArgumentException('Cada línea contable debe tener un monto mayor a 0 en DEBE o HABER.');
                }

                $sumDebe += $debe;
                $sumHaber += $haber;

                if ($cuentaLineaId === (int) $cuenta->cuenta_contable_id) {
                    $bancoEnLadoEsperado += $esSalida ? $haber : $debe;
                }

                $desc = trim((string) ($d['descripcion'] ?? '')) !== ''
                    ? trim((string) $d['descripcion'])
                    : $concepto;

                $lineasDetalle[] = [
                    'cuenta_contable_id' => $cuentaLineaId,
                    'fuente_fondo_id' => !empty($d['fuente_fondo_id']) ? (int) $d['fuente_fondo_id'] : $fuenteFondoCabecera,
                    'descripcion' => $desc,
                    'debe' => $debe,
                    'haber' => $haber,
                    'es_depreciable' => (bool) ($d['es_depreciable'] ?? false),
                    'af_categoria_id' => !empty($d['af_categoria_id']) ? (int) $d['af_categoria_id'] : null,
                ];
            }

            $sumDebe = round($sumDebe, 2);
            $sumHaber = round($sumHaber, 2);
            $bancoEnLadoEsperado = round($bancoEnLadoEsperado, 2);

            $esPolizaCompleta = count($lineasDetalle) >= 2
                && abs($sumDebe - $sumHaber) <= 0.001
                && abs($bancoEnLadoEsperado - $monto) <= 0.009;

            if ($esPolizaCompleta) {
                foreach ($lineasDetalle as $ld) {
                    $bancoCtbId = null;
                    if ($ld['cuenta_contable_id'] === (int) $cuenta->cuenta_contable_id) {
                        $bancoCtbId = $cuenta->id;
                    } elseif ($cuentaDestino && $ld['cuenta_contable_id'] === (int) $cuentaDestino->cuenta_contable_id) {
                        $bancoCtbId = $cuentaDestino->id;
                    }

                    $lineasPoliza[] = [
                        'cuenta_contable_id' => $ld['cuenta_contable_id'],
                        'fuente_fondo_id' => $ld['fuente_fondo_id'],
                        'debe' => $ld['debe'],
                        'haber' => $ld['haber'],
                        'detalle' => $ld['descripcion'],
                        'proveedor_id' => $proveedorId,
                        'banco_ctb_id' => $bancoCtbId,
                    ];
                }
            } else {
                // Modo contrapartida automática: agregamos la línea del banco por $monto
                $netoEsperado = $esSalida ? round($sumDebe - $sumHaber, 2) : round($sumHaber - $sumDebe, 2);
                if (abs($netoEsperado - $monto) > 0.009) {
                    throw new InvalidArgumentException(
                        sprintf(
                            'El detalle contable (Debe Q%s / Haber Q%s, neto Q%s) no coincide con el monto del documento (Q%s).',
                            number_format($sumDebe, 2, '.', ''),
                            number_format($sumHaber, 2, '.', ''),
                            number_format($netoEsperado, 2, '.', ''),
                            number_format($monto, 2, '.', '')
                        )
                    );
                }

                if (!$esSalida) {
                    $lineasPoliza[] = [
                        'cuenta_contable_id' => (int) $cuenta->cuenta_contable_id,
                        'fuente_fondo_id' => $fuenteFondoCabecera,
                        'debe' => $monto,
                        'haber' => 0.00,
                        'detalle' => "{$tipo} #{$numDoc} — {$concepto}",
                        'proveedor_id' => $proveedorId,
                        'banco_ctb_id' => $cuenta->id,
                    ];
                }

                foreach ($lineasDetalle as $ld) {
                    $bancoCtbId = ($cuentaDestino && $ld['cuenta_contable_id'] === (int) $cuentaDestino->cuenta_contable_id)
                        ? $cuentaDestino->id
                        : null;

                    $lineasPoliza[] = [
                        'cuenta_contable_id' => $ld['cuenta_contable_id'],
                        'fuente_fondo_id' => $ld['fuente_fondo_id'],
                        'debe' => $ld['debe'],
                        'haber' => $ld['haber'],
                        'detalle' => $ld['descripcion'],
                        'proveedor_id' => $proveedorId,
                        'banco_ctb_id' => $bancoCtbId,
                    ];
                }

                if ($esSalida) {
                    $lineasPoliza[] = [
                        'cuenta_contable_id' => (int) $cuenta->cuenta_contable_id,
                        'fuente_fondo_id' => $fuenteFondoCabecera,
                        'debe' => 0.00,
                        'haber' => $monto,
                        'detalle' => "{$tipo} #{$numDoc} — {$concepto}",
                        'proveedor_id' => $proveedorId,
                        'banco_ctb_id' => $cuenta->id,
                    ];
                }
            }
        } elseif ($tipo === 'TRANSFERENCIA_SALIDA' && $cuentaDestino) {
            $lineasPoliza = [
                [
                    'cuenta_contable_id' => (int) $cuentaDestino->cuenta_contable_id,
                    'fuente_fondo_id' => $fuenteFondoCabecera,
                    'debe' => $monto,
                    'haber' => 0.00,
                    'detalle' => "Transferencia recibida de {$cuenta->nombre_banco} #{$numDoc}",
                    'proveedor_id' => $proveedorId,
                    'banco_ctb_id' => $cuentaDestino->id,
                ],
                [
                    'cuenta_contable_id' => (int) $cuenta->cuenta_contable_id,
                    'fuente_fondo_id' => $fuenteFondoCabecera,
                    'debe' => 0.00,
                    'haber' => $monto,
                    'detalle' => "Transferencia enviada a {$cuentaDestino->nombre_banco} #{$numDoc}",
                    'proveedor_id' => $proveedorId,
                    'banco_ctb_id' => $cuenta->id,
                ],
            ];
        } elseif ($tipo === 'NOTA_DEBITO') {
            $contrapartidaId = !empty($data['cuenta_contrapartida_id'])
                ? $this->validarCuentaDetalle((int) $data['cuenta_contrapartida_id'])->id
                : $this->resolverCuentaContrapartidaDefault('gasto', (int) $cuenta->cuenta_contable_id);

            $lineasPoliza = [
                [
                    'cuenta_contable_id' => $contrapartidaId,
                    'fuente_fondo_id' => $fuenteFondoCabecera,
                    'debe' => $monto,
                    'haber' => 0.00,
                    'detalle' => $concepto,
                    'proveedor_id' => $proveedorId,
                    'banco_ctb_id' => null,
                ],
                [
                    'cuenta_contable_id' => (int) $cuenta->cuenta_contable_id,
                    'fuente_fondo_id' => $fuenteFondoCabecera,
                    'debe' => 0.00,
                    'haber' => $monto,
                    'detalle' => "{$tipo} #{$numDoc} — {$concepto}",
                    'proveedor_id' => $proveedorId,
                    'banco_ctb_id' => $cuenta->id,
                ],
            ];
        } else {
            // DEPOSITO o NOTA_CREDITO
            $origenFondos = $data['origen_fondos'] ?? $existente?->origen_fondos;
            $contexto = match (true) {
                $tipo === 'DEPOSITO' && $origenFondos === 'BOVEDA' => 'boveda',
                $tipo === 'DEPOSITO' => 'caja',
                default => 'ingreso',
            };
            $contrapartidaId = !empty($data['cuenta_contrapartida_id'])
                ? $this->validarCuentaDetalle((int) $data['cuenta_contrapartida_id'])->id
                : $this->resolverCuentaContrapartidaDefault($contexto, (int) $cuenta->cuenta_contable_id);

            $lineasPoliza = [
                [
                    'cuenta_contable_id' => (int) $cuenta->cuenta_contable_id,
                    'fuente_fondo_id' => $fuenteFondoCabecera,
                    'debe' => $monto,
                    'haber' => 0.00,
                    'detalle' => "{$tipo} #{$numDoc} — {$concepto}",
                    'proveedor_id' => $proveedorId,
                    'banco_ctb_id' => $cuenta->id,
                ],
                [
                    'cuenta_contable_id' => $contrapartidaId,
                    'fuente_fondo_id' => $fuenteFondoCabecera,
                    'debe' => 0.00,
                    'haber' => $monto,
                    'detalle' => $concepto,
                    'proveedor_id' => $proveedorId,
                    'banco_ctb_id' => null,
                ],
            ];
        }

        if (count($lineasPoliza) < 2) {
            throw new InvalidArgumentException('La póliza del movimiento bancario requiere al menos 2 líneas contables.');
        }

        $totalDebe = round(array_sum(array_map(fn ($l) => (float) ($l['debe'] ?? 0), $lineasPoliza)), 2);
        $totalHaber = round(array_sum(array_map(fn ($l) => (float) ($l['haber'] ?? 0), $lineasPoliza)), 2);
        if (abs($totalDebe - $totalHaber) > 0.001) {
            throw new InvalidArgumentException(
                sprintf(
                    'La póliza no cuadra: Debe Q%s ≠ Haber Q%s.',
                    number_format($totalDebe, 2, '.', ''),
                    number_format($totalHaber, 2, '.', '')
                )
            );
        }

        return [
            'tipo' => $tipo,
            'tipo_poliza_codigo' => $this->codigoPolizaParaTipoMovimiento($tipo),
            'numero_documento' => $numDoc,
            'fecha' => $fecha,
            'fecha_contable' => $fechaContable,
            'beneficiario' => $beneficiario,
            'destino' => $destino,
            'concepto' => $concepto,
            'cantidad_letras' => $this->numeroALetras->convertir($monto),
            'monto' => $monto,
            'cuenta_destino' => $cuentaDestino,
            'lineas_detalle' => $lineasDetalle,
            'lineas_poliza' => $lineasPoliza,
            'es_salida' => $esSalida,
        ];
    }

    public function validarCuentaDetalle(int $cuentaId): CtbNomenclatura
    {
        $cuenta = CtbNomenclatura::findOrFail($cuentaId);
        if (!$cuenta->acepta_movimientos) {
            throw new InvalidArgumentException("La cuenta contable {$cuenta->codigo_cuenta} - {$cuenta->nombre_cuenta} no acepta movimientos. Seleccione una cuenta de detalle.");
        }
        return $cuenta;
    }

    public function crearPolizaBancaria(
        string $tipoCodigo,
        string $tipoOrigen,
        string $fecha,
        string $numeroDocumento,
        string $glosa,
        int $sucursalId,
        int $monedaId,
        array $lineas,
        ?int $userId = null,
        ?string $fechaContable = null,
        ?string $codAux = null,
        ?string $docBanco = null,
        ?int $usuarioAsignadoId = null,
        ?int $fuenteFondoId = null
    ): CtbDiario {
        if (count($lineas) < 2) {
            throw new RuntimeException('La póliza bancaria requiere al menos 2 líneas contables.');
        }

        $totalDebe = 0.0;
        $totalHaber = 0.0;
        foreach ($lineas as $linea) {
            $this->validarCuentaDetalle((int) $linea['cuenta_contable_id']);
            $totalDebe += round((float) ($linea['debe'] ?? 0), 2);
            $totalHaber += round((float) ($linea['haber'] ?? 0), 2);
        }

        if (abs($totalDebe - $totalHaber) >= 0.009) {
            throw new RuntimeException(
                sprintf(
                    'La póliza bancaria no cuadra: Debe Q%s ≠ Haber Q%s.',
                    number_format($totalDebe, 2, '.', ''),
                    number_format($totalHaber, 2, '.', '')
                )
            );
        }

        $tipoPoliza = $this->obtenerOCrearTipoPoliza($tipoCodigo);
        $numeroComprobante = $this->contabilidadService->generarNumeroComprobante($tipoCodigo, $sucursalId);

        $diario = CtbDiario::create([
            'numero_comprobante' => $numeroComprobante,
            'tipo_poliza_id' => $tipoPoliza->id,
            'moneda_id' => $monedaId,
            'tipo_origen' => $tipoOrigen,
            'numero_documento' => mb_substr($numeroDocumento, 0, 50),
            'doc_banco' => $docBanco ? mb_substr($docBanco, 0, 60) : null,
            'cod_aux' => $codAux,
            'glosa' => $glosa,
            'fecha_documento' => $fecha,
            'fecha_contabilizacion' => $fechaContable ?: $fecha,
            'sucursal_id' => $sucursalId,
            'centro_costo_sucursal_id' => $sucursalId,
            'usuario_id' => $userId ?? Auth::id() ?? 1,
            'usuario_asignado_id' => $usuarioAsignadoId ?? ($userId ?? Auth::id()),
            'fuente_fondo_id' => $fuenteFondoId,
            'estado' => 'registrado',
            'editable' => false,
        ]);

        foreach ($lineas as $linea) {
            CtbMovimiento::create([
                'diario_id' => $diario->id,
                'cuenta_contable_id' => (int) $linea['cuenta_contable_id'],
                'debe' => round((float) ($linea['debe'] ?? 0), 2),
                'haber' => round((float) ($linea['haber'] ?? 0), 2),
                'numero_comprobante' => $numeroComprobante,
                'detalle' => $linea['detalle'] ?? $glosa,
                'proveedor_id' => $linea['proveedor_id'] ?? null,
                'banco_ctb_id' => $linea['banco_ctb_id'] ?? null,
                'fuente_fondo_id' => $linea['fuente_fondo_id'] ?? $fuenteFondoId,
            ]);
        }

        return $diario->load('movimientos');
    }

    public function resolverCuentaContrapartidaDefault(string $contexto, int $excluirCuentaId): int
    {
        $patrones = match ($contexto) {
            'caja' => ['%caja general%', '%caja%'],
            'boveda' => ['%bóveda%', '%boveda%', '%caja general%', '%caja%'],
            'gasto' => ['%gasto%', '%varios%', '%otro%'],
            'ingreso' => ['%ingreso%', '%otros ingresos%', '%diversos%'],
            default => ['%caja%', '%gasto%'],
        };

        foreach ($patrones as $like) {
            $id = CtbNomenclatura::where('acepta_movimientos', true)
                ->where('id', '!=', $excluirCuentaId)
                ->whereRaw('LOWER(nombre_cuenta) LIKE ?', [$like])
                ->orderBy('codigo_cuenta')
                ->value('id');
            if ($id) {
                return (int) $id;
            }
        }

        $fallbackId = CtbNomenclatura::where('acepta_movimientos', true)
            ->where('id', '!=', $excluirCuentaId)
            ->orderBy('codigo_cuenta')
            ->value('id');

        if (!$fallbackId) {
            throw new InvalidArgumentException('No existe una cuenta contable de detalle para la contrapartida. Configura la nomenclatura o selecciona una cuenta explícita.');
        }

        return (int) $fallbackId;
    }

    private function obtenerOCrearTipoPoliza(string $codigo): CtbTipoPoliza
    {
        return TiposPolizaBancaria::obtenerOCrear($codigo);
    }

    private function enviarABandejaDepreciableSiAplica(
        BancoMovimientoDetalle $detalle,
        BancoMovimiento $movimiento,
        int $sucursalId,
        ?int $proveedorId
    ): void {
        if (!$detalle->es_depreciable || !Schema::hasTable('af_bandeja_pendientes')) {
            return;
        }

        DB::table('af_bandeja_pendientes')->insertOrIgnore([
            'origen_modulo' => 'BANCOS',
            'origen_id' => $movimiento->id,
            'origen_linea_id' => $detalle->id,
            'fecha_adquisicion' => $movimiento->fecha->toDateString(),
            'descripcion' => $detalle->descripcion ?: $movimiento->concepto,
            'costo_adquisicion' => round((float) ($detalle->debe > 0 ? $detalle->debe : $movimiento->monto), 2),
            'af_categoria_id' => $detalle->af_categoria_id,
            'proveedor_id' => $proveedorId,
            'sucursal_id' => $sucursalId,
            'estado' => 'PENDIENTE',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
