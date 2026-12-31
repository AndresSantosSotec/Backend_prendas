<?php

namespace App\Services\Reportes\Buro;

class BuroFormato
{
    public const CREDIREF_A = 14;
    public const CREDIREF_B = 131;
    public const CREDIREF_C = 255;
    public const CREDIREF_D = 82;
    public const CREDIREF_E = 12;

    public static function sinTildes(string $texto): string
    {
        $mapa = [
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            'À' => 'A', 'È' => 'E', 'Ì' => 'I', 'Ò' => 'O', 'Ù' => 'U',
        ];

        return strtr($texto, $mapa);
    }

    public static function texto(string $valor, int $ancho, bool $mayusculas = true): string
    {
        $limpio = self::sinTildes($valor);
        $limpio = preg_replace('/[\r\n\t|]+/', ' ', $limpio) ?? '';
        $limpio = trim($limpio);
        if ($mayusculas) {
            $limpio = mb_strtoupper($limpio, 'UTF-8');
        }
        $limpio = mb_substr($limpio, 0, $ancho, 'UTF-8');

        return str_pad($limpio, $ancho, ' ', STR_PAD_RIGHT);
    }

    public static function monto(float $valor, int $ancho): string
    {
        $formateado = number_format(max(0, $valor), 2, '.', '');

        return str_pad($formateado, $ancho, '0', STR_PAD_LEFT);
    }

    public static function soloDigitos(?string $valor): string
    {
        return preg_replace('/\D+/', '', (string) $valor) ?? '';
    }

    public static function alfanumerico(?string $valor): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $valor) ?? '');
    }

    public static function partirNombre(?string $nombres, ?string $apellidos): array
    {
        $noms = preg_split('/\s+/', trim((string) $nombres)) ?: [];
        $apes = preg_split('/\s+/', trim((string) $apellidos)) ?: [];
        $noms = array_values(array_filter($noms, fn ($p) => $p !== ''));
        $apes = array_values(array_filter($apes, fn ($p) => $p !== ''));

        return [
            'primer_name' => $noms[0] ?? '',
            'segundo_name' => $noms[1] ?? '',
            'tercer_name' => implode(' ', array_slice($noms, 2)),
            'primer_last' => $apes[0] ?? '',
            'segundo_last' => $apes[1] ?? '',
        ];
    }

    public static function limpiarCeldaTransUnion(?string $valor): string
    {
        $limpio = str_replace(["\r", "\n", '|'], ' ', (string) $valor);

        return trim($limpio);
    }
}
