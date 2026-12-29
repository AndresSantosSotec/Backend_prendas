<?php

namespace App\Support\Bancos;

use App\Models\Contabilidad\CtbTipoPoliza;
use Illuminate\Support\Facades\Schema;

/**
 * Mapeo centralizado y estable de códigos de pólizas bancarias.
 * Evita IDs numéricos hardcodeados y garantiza compatibilidad MySQL / SQLite.
 */
final class TiposPolizaBancaria
{
    public const CHEQUE = 'PC';
    public const APERTURA = 'PA';
    public const DEPOSITO = 'DP';
    public const NOTA_CREDITO = 'NC';
    public const NOTA_DEBITO = 'ND';
    public const TRANSFERENCIA = 'PT';

    public const COD_AUX_CHEQUES = 'CHEQUES';
    public const COD_AUX_DEPOSITOS = 'DEPOSITOS_BANCOS';

    private const NOMBRES = [
        self::CHEQUE => ['nombre' => 'Póliza de Cheques', 'descripcion' => 'Registra pagos realizados mediante cheque'],
        self::APERTURA => ['nombre' => 'Partida de Apertura', 'descripcion' => 'Registra saldos iniciales y apertura de ejercicio contable'],
        self::DEPOSITO => ['nombre' => 'Depósito Bancario', 'descripcion' => 'Registra depósitos bancarios desde caja, bóveda u otros orígenes'],
        self::NOTA_CREDITO => ['nombre' => 'Nota de Crédito Bancaria', 'descripcion' => 'Registra abonos y notas de crédito emitidas por el banco'],
        self::NOTA_DEBITO => ['nombre' => 'Nota de Débito Bancaria', 'descripcion' => 'Registra cargos, comisiones y notas de débito emitidas por el banco'],
        self::TRANSFERENCIA => ['nombre' => 'Póliza de Transferencias', 'descripcion' => 'Registra transferencias bancarias y movimientos entre cuentas'],
        'PI' => ['nombre' => 'Póliza de Ingresos', 'descripcion' => 'Registra ingresos operacionales'],
        'PE' => ['nombre' => 'Póliza de Egresos', 'descripcion' => 'Registra egresos operacionales'],
        'PD' => ['nombre' => 'Póliza de Diario', 'descripcion' => 'Registra ajustes, reclasificaciones y provisiones'],
    ];

    /**
     * Códigos permitidos para el submódulo de depósitos, notas y transferencias.
     *
     * @return array<int, string>
     */
    public static function codigosDepositosYTransferencias(): array
    {
        return [
            self::DEPOSITO,
            self::NOTA_CREDITO,
            self::NOTA_DEBITO,
            self::TRANSFERENCIA,
        ];
    }

    public static function obtenerOCrear(string $codigo): CtbTipoPoliza
    {
        $cod = strtoupper(trim($codigo));
        $poliza = CtbTipoPoliza::where('codigo', $cod)->first();
        if ($poliza) {
            return $poliza;
        }

        $meta = self::NOMBRES[$cod] ?? [
            'nombre' => "Póliza {$cod}",
            'descripcion' => 'Generada automáticamente por el módulo de Bancos',
        ];

        $payload = [
            'codigo' => $cod,
            'nombre' => $meta['nombre'],
            'descripcion' => $meta['descripcion'],
        ];

        if (Schema::hasColumn('ctb_tipo_poliza', 'activo')) {
            $payload['activo'] = true;
        }
        if (Schema::hasColumn('ctb_tipo_poliza', 'estado')) {
            $payload['estado'] = true;
        }

        return CtbTipoPoliza::create($payload);
    }

    public static function idDe(string $codigo): int
    {
        return (int) self::obtenerOCrear($codigo)->id;
    }

    public static function idApertura(): ?int
    {
        $id = CtbTipoPoliza::where('codigo', self::APERTURA)->value('id');
        return $id ? (int) $id : null;
    }
}
