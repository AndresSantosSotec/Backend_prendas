<?php

namespace Tests\Unit;

use App\Services\ActivosFijos\DepreciacionService;
use App\Services\Bancos\ConciliacionBancariaService;
use App\Services\Nominas\NominaGuatemalaService;
use PHPUnit\Framework\TestCase;

class ExtensionDigiPrendaTest extends TestCase
{
    public function test_conciliacion_bancaria_cuadra_exacto(): void
    {
        $svc = new ConciliacionBancariaService();
        $res = $svc->calcularCuadre(
            saldoLibros: 15000.00,
            saldoBanco: 16200.00,
            depositosEnTransito: 800.00,
            chequesEnCirculacion: 2000.00,
            ajustes: 0.00
        );
        $this->assertTrue($res['cuadra']);
        $this->assertSame(0.00, $res['diferencia']);
        $this->assertSame(15000.00, $res['saldo_banco_ajustado']);
    }

    public function test_depreciacion_bisiesto_366_vs_365_pro_rata_terreno_y_tope_residual(): void
    {
        $dep = new DepreciacionService();

        // Terreno 0% no deprecia
        $terreno = $dep->calcularPeriodo(100000.00, 0.00, 0.00, 0.00, '2024-01-01', 2024, 2);
        $this->assertSame(0.00, $terreno['monto_depreciacion']);

        // Año bisiesto 2024 (366 días), febrero tiene 29 días
        $feb2024 = $dep->calcularPeriodo(12000.00, 2000.00, 20.00, 0.00, '2024-01-01', 2024, 2);
        $this->assertSame(366, $feb2024['dias_anio']);
        $this->assertSame(29, $feb2024['dias_periodo']);
        $this->assertSame(round((2000.00 / 366) * 29, 2), $feb2024['monto_depreciacion']);

        // Pro-rata primer mes: adquirido el 16 de abril (15 días de abril: 16..30)
        $prorata = $dep->calcularPeriodo(10000.00, 0.00, 20.00, 0.00, '2025-04-16', 2025, 4);
        $this->assertSame(365, $prorata['dias_anio']);
        $this->assertSame(15, $prorata['dias_periodo']);
        $this->assertSame(round((2000.00 / 365) * 15, 2), $prorata['monto_depreciacion']);

        // Tope estricto contra valor residual (no puede exceder Base = 10,000)
        $tope = $dep->calcularPeriodo(12000.00, 2000.00, 33.33, 9950.00, '2022-01-01', 2025, 5);
        $this->assertSame(50.00, $tope['monto_depreciacion']);
        $this->assertSame(10000.00, $tope['depreciacion_acumulada']);
        $this->assertSame(2000.00, $tope['valor_en_libros']);

        // Baja con utilidad
        $baja = $dep->calcularResultadoBaja(10000.00, 8000.00, 2500.00);
        $this->assertSame(2000.00, $baja['valor_en_libros']);
        $this->assertSame(500.00, $baja['resultado']);
        $this->assertSame('UTILIDAD', $baja['tipo_resultado']);
    }

    public function test_nomina_guatemala_igss_complemento_isr_prioridad_neto_y_prestaciones(): void
    {
        $nom = new NominaGuatemalaService();

        // Horas extra 1.5x jornada DIURNO (8h) vs NOCTURNO (6h)
        $heDiurno = $nom->calcularHorasExtra(4800.00, 10, 'DIURNO');
        $heNocturno = $nom->calcularHorasExtra(4800.00, 10, 'NOCTURNO');
        $this->assertSame(300.00, $heDiurno);
        $this->assertSame(400.00, $heNocturno);

        // IGSS GENERAL (4.83% / 10.67%) vs SOLO_EMA (3% / 6.67%) + Complemento por base mínima
        $igssGen = $nom->calcularIgssYAportes(4000.00, 'GENERAL', 0.0);
        $this->assertSame(193.20, $igssGen['igss_laboral']);
        $this->assertSame(426.80, $igssGen['igss_patronal']);

        $igssEma = $nom->calcularIgssYAportes(3000.00, 'SOLO_EMA', 3500.00);
        $this->assertSame(90.00, $igssEma['igss_laboral']);
        $this->assertGreaterThan(0.0, $igssEma['complemento_igss']);

        // Prioridad legal de descuentos: jamás emitir salario_neto < 0
        $liq = $nom->calcularNominaMensual([
            'salario_ordinario' => 3500.00,
            'bonificacion_incentivo' => 250.00,
            'anticipo_quincenal' => 2000.00,
            'otros_descuentos' => 5000.00, // excede lo disponible
        ]);
        $this->assertSame(0.00, $liq['salario_neto']);
        $this->assertSame($liq['total_devengado'], $liq['total_deducciones']);

        // Aguinaldo 100% vs 50/50 y Bono 14
        $this->assertSame(5000.00, $nom->calcularAguinaldo(5000.00, 365, false));
        $this->assertSame(2500.00, $nom->calcularAguinaldo(5000.00, 365, true));
        $this->assertSame(5000.00, $nom->calcularBono14(5000.00, 365));

        // Finiquito art. 82: despido injustificado incluye indemnización; renuncia = 0
        $finDesp = $nom->calcularFiniquito(6000.00, 365, 180, 180, 15, true);
        $finRen = $nom->calcularFiniquito(6000.00, 365, 180, 180, 15, false);
        $this->assertSame(7000.00, $finDesp['indemnizacion']);
        $this->assertSame(0.00, $finRen['indemnizacion']);
    }
}
