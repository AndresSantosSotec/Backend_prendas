<?php

namespace App\Services\Bancos;

/**
 * Convierte montos numéricos a texto oficial en español para cheques voucher.
 * Ejemplo: 1250.50 -> "UN MIL DOSCIENTOS CINCUENTA QUETZALES CON 50/100"
 */
class NumeroALetrasService
{
    private const UNIDADES = [
        '', 'UN', 'DOS', 'TRES', 'CUATRO', 'CINCO', 'SEIS', 'SIETE', 'OCHO', 'NUEVE',
        'DIEZ', 'ONCE', 'DOCE', 'TRECE', 'CATORCE', 'QUINCE', 'DIECISEIS', 'DIECISIETE', 'DIECIOCHO', 'DIECINUEVE',
        'VEINTE', 'VEINTIUN', 'VEINTIDOS', 'VEINTITRES', 'VEINTICUATRO', 'VEINTICINCO', 'VEINTISEIS', 'VEINTISIETE', 'VEINTIOCHO', 'VEINTINUEVE',
    ];

    private const DECENAS = [
        '', '', '', 'TREINTA', 'CUARENTA', 'CINCUENTA', 'SESENTA', 'SETENTA', 'OCHENTA', 'NOVENTA',
    ];

    private const CENTENAS = [
        '', 'CIENTO', 'DOSCIENTOS', 'TRESCIENTOS', 'CUATROCIENTOS', 'QUINIENTOS',
        'SEISCIENTOS', 'SETECIENTOS', 'OCHOCIENTOS', 'NOVECIENTOS',
    ];

    public function convertir(
        float $monto,
        string $monedaPlural = 'QUETZALES',
        string $monedaSingular = 'QUETZAL'
    ): string {
        $monto = max(0.0, round($monto, 2));
        $entero = (int) floor($monto);
        $centavos = (int) round(($monto - $entero) * 100);

        if ($centavos >= 100) {
            $entero++;
            $centavos -= 100;
        }

        $centavosStr = str_pad((string) $centavos, 2, '0', STR_PAD_LEFT);
        $moneda = $entero === 1 ? strtoupper(trim($monedaSingular)) : strtoupper(trim($monedaPlural));

        if ($entero === 0) {
            return "CERO {$moneda} CON {$centavosStr}/100";
        }

        $letras = trim($this->convertirEntero($entero));

        return "{$letras} {$moneda} CON {$centavosStr}/100";
    }

    private function convertirEntero(int $n): string
    {
        if ($n === 0) {
            return '';
        }

        if ($n < 30) {
            return self::UNIDADES[$n];
        }

        if ($n < 100) {
            $decena = intdiv($n, 10);
            $unidad = $n % 10;
            if ($unidad === 0) {
                return self::DECENAS[$decena];
            }
            return self::DECENAS[$decena] . ' Y ' . self::UNIDADES[$unidad];
        }

        if ($n === 100) {
            return 'CIEN';
        }

        if ($n < 1000) {
            $centena = intdiv($n, 100);
            $resto = $n % 100;
            return trim(self::CENTENAS[$centena] . ' ' . $this->convertirEntero($resto));
        }

        if ($n < 1000000) {
            $miles = intdiv($n, 1000);
            $resto = $n % 1000;
            $prefijo = $miles === 1 ? 'UN MIL' : ($this->convertirEntero($miles) . ' MIL');
            return trim($prefijo . ' ' . $this->convertirEntero($resto));
        }

        if ($n < 1000000000) {
            $millones = intdiv($n, 1000000);
            $resto = $n % 1000000;
            $prefijo = $millones === 1 ? 'UN MILLON' : ($this->convertirEntero($millones) . ' MILLONES');
            return trim($prefijo . ' ' . $this->convertirEntero($resto));
        }

        $milesMillones = intdiv($n, 1000000000);
        $resto = $n % 1000000000;
        $prefijo = $milesMillones === 1 ? 'UN MIL MILLONES' : ($this->convertirEntero($milesMillones) . ' MIL MILLONES');
        return trim($prefijo . ' ' . $this->convertirEntero($resto));
    }
}
