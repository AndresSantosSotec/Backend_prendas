<?php

namespace App\Http\Controllers;

use App\Models\CreditoPrendario;
use App\Models\CreditoMovimiento;
use App\Services\PagoService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PagoController extends Controller
{
    protected $pagoService;

    public function __construct(PagoService $pagoService)
    {
        $this->pagoService = $pagoService;
    }

    /**
     * Obtener cálculo proyectado de pago al día de hoy.
     */
    public function calcularPago(Request $request, string $id)
    {
        try {
            $credito = CreditoPrendario::findOrFail($id);

            // Recalcular mora en cuotas vencidas antes de calcular deuda
            app(\App\Services\MoraService::class)->recalcularMoraCredito($credito);
            $credito->refresh();

            $fechaCalculo = $request->filled('fecha_calculo') ? \Carbon\Carbon::parse($request->input('fecha_calculo')) : null;
            $descuentoPorcentaje = $request->filled('descuento_porcentaje') ? (float) $request->input('descuento_porcentaje') : null;
            $calculo = $this->pagoService->calcularDeudaAlDia($credito, $fechaCalculo, $descuentoPorcentaje);

            return response()->json([
                'success' => true,
                'data' => $calculo
            ]);

        } catch (\Exception $e) {
            Log::error('Error al calcular pago: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al calcular montos de pago',
                'error' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }

    /**
     * Ejecutar un pago (Cuota, Renovación, Adelanto, Abono/Parcial, Liquidación).
     */
    public function ejecutarPago(Request $request, string $id)
    {
        $request->validate([
            'tipo' => 'required|in:CUOTA,RENOVACION,ADELANTO,PARCIAL,LIQUIDACION,LIBRE',
            'monto' => 'required|numeric|min:0.01',
            'metodo_pago' => 'nullable|string',
            'referencia' => 'nullable|string',
            'observaciones' => 'nullable|string',
            'idempotency_key' => 'required|string|uuid',
            'periodos' => 'nullable|integer|min:1|max:12', // Para RENOVACION
            'cuotas' => 'nullable|integer|min:1|max:10', // Para ADELANTO
            'porcentaje_descuento' => 'nullable|numeric|min:0|max:100',
            'monto_descuento' => 'nullable|numeric|min:0',
            'descuento_motivo' => 'nullable|string',
            'recalcular_plan_pagos' => 'nullable|boolean',
            // Pago libre: el cajero elige cuánto va a mora / interés / otros / capital
            'monto_mora' => 'nullable|numeric|min:0',
            'monto_interes' => 'nullable|numeric|min:0',
            'monto_otros' => 'nullable|numeric|min:0',
            'monto_capital' => 'nullable|numeric|min:0',
            'extender_plazo' => 'nullable|boolean',
            'correr_fecha_periodo' => 'nullable|boolean',
        ]);

        try {
            $data = $request->all();
            $data['credito_id'] = $id;

            $movimiento = $this->pagoService->ejecutarPago($data);

            if (((float) ($data['porcentaje_descuento'] ?? 0)) > 0 || ((float) ($data['monto_descuento'] ?? 0)) > 0) {
                try {
                    $creditoNotif = CreditoPrendario::find($id);
                    app(\App\Services\NotificacionService::class)->notificar([
                        'sucursal_id' => $creditoNotif?->sucursal_id,
                        'rol_destino' => 'administrador',
                        'tipo' => 'DESCUENTO',
                        'titulo' => "Descuento aplicado en pago (#{$creditoNotif?->numero_credito})",
                        'mensaje' => "Porcentaje: " . ((float) ($data['porcentaje_descuento'] ?? 0)) . "% | Monto: Q" . number_format((float) ($data['monto_descuento'] ?? 0), 2) . ". Motivo: " . ($data['descuento_motivo'] ?? 'No especificado'),
                        'modulo' => 'creditos',
                        'referencia_id' => (int) $id,
                        'prioridad' => 'alta',
                    ]);
                } catch (\Throwable) {
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Pago procesado exitosamente',
                'data' => $movimiento
            ]);

        } catch (\Exception $e) {
            Log::error('Error al ejecutar pago: ' . $e->getMessage());

            $mensaje = $e->getMessage();
            $status = 422;
            if (str_contains(strtolower($mensaje), 'ya fue procesada')) {
                $status = 409;
            }

            return response()->json([
                'success' => false,
                'message' => $mensaje, // Mensaje seguro para el usuario (validaciones de negocio)
            ], $status);
        }
    }

    /**
     * Generar recibo PDF de un movimiento/pago específico de un crédito prendario.
     * GET /api/v1/creditos-prendarios/{id}/movimientos/{movimientoId}/recibo
     */
    public function generarReciboPago(string $creditoId, string $movimientoId)
    {
        try {
            $credito = CreditoPrendario::with(['cliente', 'prendas', 'sucursal'])->findOrFail($creditoId);

            $movimiento = CreditoMovimiento::with('usuario')
                ->where('credito_prendario_id', $creditoId)
                ->findOrFail($movimientoId);

            $cliente  = $credito->cliente;
            $prendas  = $credito->prendas;
            $sucursal = $credito->sucursal;

            $datosPlantilla = \App\Services\PdfDocumentoService::obtenerDatosPlantilla('recibo_pago', $sucursal?->id, [
                'credito'    => $credito,
                'movimiento' => $movimiento,
                'cliente'    => $cliente,
                'prendas'    => $prendas,
                'sucursal'   => $sucursal,
            ]);

            $vista = \App\Services\PdfDocumentoService::resolverVista('recibo_pago', 'creditos.recibo_pago', $sucursal?->id);
            $pdf = Pdf::loadView($vista, $datosPlantilla);
            $pdf->setPaper('letter', 'portrait');

            $filename = 'Recibo_Pago_' . ($movimiento->numero_movimiento ?? $movimientoId) . '.pdf';

            return $pdf->stream($filename);
        } catch (\Exception $e) {
            Log::error('Error al generar recibo de pago: ' . $e->getMessage(), [
                'credito_id'     => $creditoId,
                'movimiento_id'  => $movimientoId,
                'trace'          => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error al generar el recibo: ' . $e->getMessage(),
            ], 500);
        }
    }
}
