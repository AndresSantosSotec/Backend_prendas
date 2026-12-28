<?php

namespace Tests\Unit;

use App\Services\Reportes\CalculoPrendarioReporteService;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class CalculoPrendarioReporteServiceTest extends TestCase
{
    private CalculoPrendarioReporteService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new CalculoPrendarioReporteService();
    }

    public function test_calcula_ltv_y_cobertura_exactos(): void
    {
        $this->assertSame(50.00, $this->service->calcularLTV(1000.00, 2000.00));
        $this->assertSame(200.00, $this->service->calcularCobertura(1000.00, 2000.00));
        $this->assertSame(66.67, $this->service->calcularLTV(1000.00, 1500.00));
        $this->assertSame(0.00, $this->service->calcularLTV(1000.00, 0.00));
        $this->assertSame(0.00, $this->service->calcularCobertura(0.00, 2000.00));
    }

    public function test_fecha_limite_rescate_y_semaforo_prendario(): void
    {
        $vencimiento = Carbon::parse('2026-12-10');
        $limite = $this->service->calcularFechaLimiteRescate($vencimiento, 14);
        $this->assertSame('2026-12-24', $limite->format('Y-m-d'));

        // Hoy <= Vencimiento => VIGENTE
        $this->assertSame(
            CalculoPrendarioReporteService::SEMAFORO_VIGENTE,
            $this->service->clasificarSemaforo($vencimiento, 14, Carbon::parse('2026-12-10'))
        );

        // Vencimiento < Hoy <= LimiteRescate => EN_GRACIA
        $this->assertSame(
            CalculoPrendarioReporteService::SEMAFORO_EN_GRACIA,
            $this->service->clasificarSemaforo($vencimiento, 14, Carbon::parse('2026-12-24'))
        );

        // Hoy > LimiteRescate => LISTO_PARA_REMATE
        $this->assertSame(
            CalculoPrendarioReporteService::SEMAFORO_LISTO_PARA_REMATE,
            $this->service->clasificarSemaforo($vencimiento, 14, Carbon::parse('2026-12-25'))
        );
    }

    public function test_liquidacion_remate_en_tres_escenarios(): void
    {
        // 1) Utilidad para la empresa
        $utilidad = $this->service->calcularLiquidacionRemate(
            precioVenta: 2000.00,
            saldoCapital: 1000.00,
            interesDevengado: 250.00,
            mora: 50.00,
            almacenaje: 100.00,
            seguro: 50.00,
            gastosRemate: 50.00,
            demasiaParaCliente: false
        );
        $this->assertSame(1500.00, $utilidad['saldo_total_adeudado']);
        $this->assertSame(500.00, $utilidad['resultado_remate']);
        $this->assertSame(500.00, $utilidad['utilidad']);
        $this->assertSame(0.00, $utilidad['demasia_cliente']);
        $this->assertSame(0.00, $utilidad['perdida']);
        $this->assertSame('UTILIDAD', $utilidad['clasificacion']);

        // 2) Demasía a favor del cliente
        $demasia = $this->service->calcularLiquidacionRemate(
            precioVenta: 2000.00,
            saldoCapital: 1000.00,
            interesDevengado: 250.00,
            mora: 50.00,
            almacenaje: 100.00,
            seguro: 50.00,
            gastosRemate: 50.00,
            demasiaParaCliente: true
        );
        $this->assertSame(500.00, $demasia['demasia_cliente']);
        $this->assertSame(0.00, $demasia['utilidad']);
        $this->assertSame('DEMASIA_CLIENTE', $demasia['clasificacion']);

        // 3) Pérdida / saldo insuficiente
        $perdida = $this->service->calcularLiquidacionRemate(
            precioVenta: 1200.00,
            saldoCapital: 1000.00,
            interesDevengado: 250.00,
            mora: 50.00,
            almacenaje: 100.00,
            seguro: 50.00,
            gastosRemate: 50.00
        );
        $this->assertSame(-300.00, $perdida['resultado_remate']);
        $this->assertSame(300.00, $perdida['perdida']);
        $this->assertSame('PERDIDA', $perdida['clasificacion']);
    }

    public function test_saldo_corrido_bancos_y_kardex_credito(): void
    {
        $bancos = $this->service->calcularSaldoCorridoBancos(1000.00, [
            ['deposito' => 500.00, 'retiro' => 0],
            ['deposito' => 0, 'retiro' => 300.50],
            ['deposito' => 100.50, 'retiro' => 50.00],
        ]);
        $this->assertSame(1500.00, $bancos[0]['saldo_corrido']);
        $this->assertSame(1199.50, $bancos[1]['saldo_corrido']);
        $this->assertSame(1250.00, $bancos[2]['saldo_corrido']);

        $kardex = $this->service->calcularSaldoCorridoKardex(0.00, [
            ['desembolso' => 2500.00, 'abono_capital' => 0],
            ['desembolso' => 0, 'abono_capital' => 500.00],
            ['desembolso' => 0, 'abono_capital' => 2000.00],
        ]);
        $this->assertSame(2500.00, $kardex[0]['saldo_capital']);
        $this->assertSame(2000.00, $kardex[1]['saldo_capital']);
        $this->assertSame(0.00, $kardex[2]['saldo_capital']);
    }

    public function test_desglose_ingresos_diarios_excluye_anulados_y_cuadra_total(): void
    {
        $res = $this->service->desglosarIngresosDiarios([
            ['estado' => 'activo', 'forma_pago' => 'efectivo', 'modalidad' => 'Refrendo', 'capital' => 0, 'interes' => 140, 'mora' => 10, 'almacenaje' => 15, 'seguro' => 5, 'otros' => 0],
            ['estado' => 'activo', 'forma_pago' => 'transferencia', 'modalidad' => 'Rescate', 'capital' => 1000, 'interes' => 100, 'mora' => 0, 'almacenaje' => 20, 'seguro' => 0, 'otros' => 5],
            ['estado' => 'anulado', 'forma_pago' => 'efectivo', 'modalidad' => 'Rescate', 'capital' => 5000, 'interes' => 500, 'mora' => 0, 'almacenaje' => 0, 'seguro' => 0, 'otros' => 0],
        ]);

        $this->assertSame(2, $res['totales']['cantidad']);
        $this->assertSame(1000.00, $res['totales']['capital']);
        $this->assertSame(240.00, $res['totales']['interes']);
        $this->assertSame(10.00, $res['totales']['mora']);
        $this->assertSame(35.00, $res['totales']['almacenaje']);
        $this->assertSame(5.00, $res['totales']['seguro']);
        $this->assertSame(5.00, $res['totales']['otros']);
        $this->assertSame(1295.00, $res['totales']['total']);
        $this->assertSame(170.00, $res['por_forma_pago']['efectivo']['total']);
        $this->assertSame(1125.00, $res['por_forma_pago']['transferencia']['total']);
    }
}
