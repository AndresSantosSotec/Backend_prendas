<?php

namespace App\Services\Reportes\Buro;

use Carbon\Carbon;
use RuntimeException;

class BuroCredirefReportService
{
    public function __construct(private readonly BuroDatosService $datos)
    {
    }

    /**
     * @return array{contenido:string, namefile:string, registros:int}
     */
    public function generar(int $mes, int $anio, array $filtros = []): array
    {
        $codigo = $this->datos->codigoInstitucion(1);
        if ($codigo === null) {
            throw new RuntimeException('La institución no tiene código de Crediref configurado.');
        }

        $inicio = Carbon::create($anio, $mes, 1)->startOfMonth();
        $fin = $inicio->copy()->endOfMonth();
        $fechaFin = $fin->toDateString();

        $creditos = $this->datos->obtenerCreditos(array_merge($filtros, [
            'fecha_inicio' => $inicio->toDateString(),
            'fecha_fin' => $fechaFin,
            'estado' => 'todos',
        ]));

        $lineas = [];
        $lineas[] = $this->seccionA($codigo, $fechaFin);

        foreach ($creditos as $credito) {
            $lineas[] = $this->seccionB($credito);
            $persona = clone $credito['cliente'];
            $persona->id = $credito['cliente']->cliente_id;
            $persona->municipio_cod_crediref = $credito['municipio']['cod_crediref'] ?? '10001';
            $lineas[] = $this->seccionC($persona, 'D');

            $direccion = trim((string) ($credito['cliente']->direccion ?? ''));
            if ($direccion !== '') {
                $lineas[] = $this->seccionD($direccion);
            }

            $tel1 = BuroFormato::soloDigitos($credito['cliente']->telefono ?? '');
            if (strlen($tel1) >= 6) {
                $lineas[] = $this->seccionE($tel1, 'C');
            }
            $tel2 = BuroFormato::soloDigitos($credito['cliente']->telefono_secundario ?? '');
            if (strlen($tel2) >= 6) {
                $lineas[] = $this->seccionE($tel2, 'D');
            }
        }

        $contenido = implode("\n", $lineas);
        if ($contenido !== '') {
            $contenido .= "\n";
        }

        return [
            'contenido' => $contenido,
            'namefile' => 'reporte_' . $inicio->format('Y-m-d') . 'CRD',
            'registros' => count($creditos),
        ];
    }

    public function seccionA(string $codigoInstitucion, string $fechaFin): string
    {
        $codigo = str_pad(substr(BuroFormato::soloDigitos($codigoInstitucion) ?: $codigoInstitucion, 0, 4), 4, '0', STR_PAD_LEFT);
        $fecha = Carbon::parse($fechaFin)->format('Ymd');
        $linea = 'A' . $codigo . 'A' . $fecha;
        $this->assertLen($linea, BuroFormato::CREDIREF_A, 'A');

        return $linea;
    }

    public function seccionB(array $credito): string
    {
        $garantia = BuroFormato::texto((string) ($credito['garantia']['cod_crediref'] ?? '099'), 3, false);
        $cuenta = BuroFormato::texto((string) $credito['ccodcta'], 20, false);
        $status = substr((string) $credito['status_crediref'], 0, 1);
        $linea = 'B'
            . $garantia
            . $cuenta
            . $status
            . '320'
            . str_repeat(' ', 50)
            . BuroFormato::monto((float) $credito['desembolsado'], 12)
            . BuroFormato::monto((float) $credito['saldo'], 13)
            . BuroFormato::monto((float) $credito['saldovencido'], 12)
            . BuroFormato::monto((float) $credito['cuota_mes'], 12)
            . BuroFormato::texto((string) $credito['periodo_crediref'], 1, false)
            . BuroFormato::texto((string) $credito['destino_crediref'], 3, false);

        $this->assertLen($linea, BuroFormato::CREDIREF_B, 'B');

        return $linea;
    }

    public function seccionC(object $cliente, string $vinculo): string
    {
        $partes = BuroFormato::partirNombre($cliente->nombres ?? '', $cliente->apellidos ?? '');
        $genero = match (strtolower((string) ($cliente->genero ?? ''))) {
            'masculino', 'm' => 'M',
            'femenino', 'f' => 'F',
            default => ' ',
        };
        $estadoCivil = strtoupper(substr(BuroFormato::sinTildes((string) ($cliente->estado_civil ?? ' ')), 0, 1));
        if ($estadoCivil === '') {
            $estadoCivil = ' ';
        }

        $igss = BuroFormato::soloDigitos($cliente->no_igss ?? '');
        $igssCampo = (strlen($igss) >= 8 && strlen($igss) <= 20) ? BuroFormato::texto($igss, 20, false) : str_repeat(' ', 20);

        $nit = BuroFormato::alfanumerico($cliente->nit ?? '');
        $nitCampo = (strlen($nit) >= 8 && strlen($nit) <= 20) ? BuroFormato::texto($nit, 12, false) : str_repeat(' ', 12);

        $dpi = BuroFormato::soloDigitos($cliente->dpi ?? '');
        $dpiCampo = (strlen($dpi) >= 8 && strlen($dpi) <= 20) ? BuroFormato::texto($dpi, 13, false) : str_repeat(' ', 13);

        $nacimiento = !empty($cliente->fecha_nacimiento)
            ? Carbon::parse($cliente->fecha_nacimiento)->format('Ymd')
            : str_repeat(' ', 8);

        $nacionalidad = strtoupper(substr((string) ($cliente->nacionalidad ?? 'GT'), 0, 2)) ?: 'GT';
        $idCliente = (string) ($cliente->codigo_cliente ?: ($cliente->cliente_id ?? $cliente->id ?? ''));
        $muni = (string) ($cliente->municipio_cod_crediref ?? '10001');

        $linea = 'C'
            . 'I'
            . substr($vinculo, 0, 1)
            . BuroFormato::texto($partes['primer_last'], 25)
            . BuroFormato::texto($partes['primer_name'], 25)
            . BuroFormato::texto($partes['segundo_last'], 25)
            . BuroFormato::texto(trim($partes['segundo_name'] . ' ' . $partes['tercer_name']), 25)
            . BuroFormato::texto((string) ($cliente->apellido_casada ?? ''), 25)
            . $genero
            . $estadoCivil
            . str_repeat(' ', 15)
            . str_repeat(' ', 20)
            . $igssCampo
            . str_repeat(' ', 10)
            . $nitCampo
            . $nacimiento
            . BuroFormato::texto($nacionalidad, 2, false)
            . BuroFormato::texto($idCliente, 20, false)
            . BuroFormato::texto($muni, 5, false)
            . $dpiCampo;

        $this->assertLen($linea, BuroFormato::CREDIREF_C, 'C');

        return $linea;
    }

    public function seccionD(string $direccion, string $codigoPostal = 'X'): string
    {
        $postal = strtoupper($codigoPostal) === 'X' ? str_repeat(' ', 5) : BuroFormato::texto($codigoPostal, 5, false);
        $linea = 'D' . BuroFormato::texto($direccion, 75) . $postal . 'D';
        $this->assertLen($linea, BuroFormato::CREDIREF_D, 'D');

        return $linea;
    }

    public function seccionE(string $telefono, string $tipo): string
    {
        $linea = 'E' . BuroFormato::texto(BuroFormato::soloDigitos($telefono), 10, false) . substr($tipo, 0, 1);
        $this->assertLen($linea, BuroFormato::CREDIREF_E, 'E');

        return $linea;
    }

    private function assertLen(string $linea, int $esperado, string $seccion): void
    {
        if (strlen($linea) !== $esperado) {
            throw new RuntimeException("La sección {$seccion} de Crediref midió " . strlen($linea) . " y debía medir {$esperado}.");
        }
    }
}
