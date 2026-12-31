<?php

namespace Tests\Unit;

use App\Services\Reportes\Buro\BuroCalculoService;
use App\Services\Reportes\Buro\BuroCredirefReportService;
use App\Services\Reportes\Buro\BuroDatosService;
use App\Services\Reportes\Buro\BuroFormato;
use App\Services\Reportes\Buro\BuroTransUnionReportService;
use PHPUnit\Framework\TestCase;

class BuroCreditoCalculoYFormatoTest extends TestCase
{
    public function test_saldo_saldovencido_y_atraso(): void
    {
        $calculo = new BuroCalculoService();
        $cuotas = [
            ['fecha_vencimiento' => '2026-10-15', 'capital' => 400.0, 'interes' => 40.0, 'otros' => 0.0],
            ['fecha_vencimiento' => '2026-11-15', 'capital' => 400.0, 'interes' => 40.0, 'otros' => 0.0],
            ['fecha_vencimiento' => '2026-12-15', 'capital' => 200.0, 'interes' => 20.0, 'otros' => 10.0],
        ];

        $cappag = $calculo->capitalPagado(400);
        $saldo = $calculo->saldo(1000, $cappag);
        $capcal = $calculo->capitalVencidoAcumulado($cuotas, '2026-12-31');
        $saldovencido = $calculo->saldoVencido($saldo, $capcal, $cappag);
        $atraso = $calculo->diasAtraso($cuotas, $cappag, '2026-12-31', false);

        $this->assertSame(600.0, $saldo);
        $this->assertSame(1000.0, $capcal);
        $this->assertSame(600.0, $saldovencido);
        $this->assertSame(46, $atraso);
        $this->assertSame(230.0, $calculo->cuotaMes($cuotas));
        $this->assertSame(0, $calculo->diasAtraso($cuotas, 1000, '2026-12-31', true));
        $this->assertSame(0.0, $calculo->saldoVencido(0, $capcal, 1000));
    }

    public function test_longitudes_exactas_crediref(): void
    {
        $svc = new BuroCredirefReportService(new BuroDatosService(new BuroCalculoService()));

        $this->assertSame(BuroFormato::CREDIREF_A, strlen($svc->seccionA('12', '2026-12-31')));
        $this->assertSame('A0012A20261231', $svc->seccionA('12', '2026-12-31'));

        $credito = [
            'ccodcta' => 'CP-1001',
            'status_crediref' => '0',
            'desembolsado' => 1000,
            'saldo' => 600,
            'saldovencido' => 600,
            'cuota_mes' => 230,
            'periodo_crediref' => 'M',
            'destino_crediref' => '001',
            'garantia' => ['cod_crediref' => '099'],
        ];
        $this->assertSame(BuroFormato::CREDIREF_B, strlen($svc->seccionB($credito)));

        $cliente = (object) [
            'nombres' => 'María José',
            'apellidos' => 'López Pérez',
            'apellido_casada' => '',
            'genero' => 'femenino',
            'estado_civil' => 'soltero',
            'no_igss' => '',
            'nit' => '12345678',
            'dpi' => '2500123450101',
            'fecha_nacimiento' => '1990-05-15',
            'nacionalidad' => 'GT',
            'codigo_cliente' => 'CLI-1',
            'municipio_cod_crediref' => '01001',
        ];
        $this->assertSame(BuroFormato::CREDIREF_C, strlen($svc->seccionC($cliente, 'D')));
        $this->assertSame(BuroFormato::CREDIREF_D, strlen($svc->seccionD('Zona 1, Guatemala')));
        $this->assertSame(BuroFormato::CREDIREF_E, strlen($svc->seccionE('55551234', 'C')));
        $this->assertStringStartsWith('CID', $svc->seccionC($cliente, 'D'));
    }

    public function test_transunion_tiene_49_columnas_y_mapeos(): void
    {
        $this->assertCount(49, BuroTransUnionReportService::ENCABEZADOS);

        $svc = new BuroTransUnionReportService(new BuroDatosService(new BuroCalculoService()));
        $fila = $svc->fila([
            'ccodcta' => 'CP-1001',
            'desembolsado' => 1000,
            'saldo' => 600,
            'saldovencido' => 150,
            'cuota_mes' => 230,
            'atraso' => 12,
            'cancelado' => false,
            'fecha_desembolso' => '2026-06-05',
            'fecha_vencimiento' => '2026-12-05',
            'periodo_transunion' => 'MEN',
            'municipio' => ['nombre' => 'Guatemala', 'departamento' => 'Guatemala'],
            'garantia' => ['id' => 9, 'descripcion' => 'Anillo de oro', 'cod_transunion' => 'PRN'],
            'cliente' => (object) [
                'nombres' => 'Juan Carlos',
                'apellidos' => 'Perez Lopez',
                'apellido_casada' => '',
                'dpi' => '1234-56789-0101',
                'nit' => '1234567-8',
                'fecha_nacimiento' => '1990-01-01',
                'genero' => 'masculino',
                'estado_civil' => 'casado',
                'telefono' => '55550000',
                'telefono_secundario' => '',
                'direccion' => 'Zona 1',
                'nacionalidad' => 'GT',
            ],
        ], 1);

        $this->assertCount(49, $fila);
        $this->assertSame('CRD', $fila[0]);
        $this->assertSame(1, $fila[1]);
        $this->assertSame('F', $fila[2]);
        $this->assertSame('GT', $fila[3]);
        $this->assertSame('12345678', $fila[11]);
        $this->assertSame('1234567890101', $fila[12]);
        $this->assertSame('01/01/1990', $fila[15]);
        $this->assertSame('M', $fila[16]);
        $this->assertSame('CAS', $fila[17]);
        $this->assertSame('CON', $fila[28]);
        $this->assertSame('GTQ', $fila[29]);
        $this->assertSame('CP-1001', $fila[31]);
        $this->assertSame('05/06/2026', $fila[32]);
        $this->assertSame('MEN', $fila[34]);
        $this->assertSame('VIG', $fila[35]);
        $this->assertSame('MOR', $fila[36]);
        $this->assertSame(12, $fila[38]);
        $this->assertSame('600.00', $fila[40]);
        $this->assertSame('150.00', $fila[41]);
        $this->assertSame('DIR', $fila[43]);
        $this->assertSame('PRN', $fila[44]);
        $this->assertSame('9', $fila[45]);
    }
}
