<?php

namespace App\Services\Compras;

use App\Models\Compras\CompraOperativa;
use App\Models\Compras\CompraOperativaDetalle;
use App\Models\Compras\CxpAbono;
use App\Models\Compras\FelNotaCredito;
use App\Models\Compras\Proveedor;
use App\Models\Compras\RetencionFiscal;
use App\Models\Contabilidad\CtbBanco;
use App\Models\Contabilidad\CtbDiario;
use App\Models\Contabilidad\CtbNomenclatura;
use App\Models\IdempotencyKey;
use App\Models\Moneda;
use App\Models\MovimientoCaja;
use App\Models\Sucursal;
use App\Models\Venta;
use App\Services\AuditoriaService;
use App\Services\Bancos\BancoOperacionService;
use App\Services\CajaService;
use App\Services\Contabilidad\PeriodoContableService;
use App\Services\FelService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class ComprasOperativasService
{
    public function __construct(
        private readonly PeriodoContableService $periodoService,
        private readonly BancoOperacionService $bancoService,
        private readonly FelService $felService
    ) {
    }

    // ==================== 1. PROVEEDORES AUTÓNOMOS ====================

    public function listarProveedores(string $buscar = '', ?bool $soloActivos = null)
    {
        $buscar = trim($buscar);
        return Proveedor::query()
            ->when($buscar !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('razon_social', 'like', "%{$buscar}%")
                ->orWhere('nit', 'like', "%{$buscar}%")
                ->orWhere('nombre_comercial', 'like', "%{$buscar}%")))
            ->when($soloActivos === true, fn ($q) => $q->where('activo', true))
            ->when($soloActivos === false, fn ($q) => $q->where('activo', false))
            ->orderBy('razon_social')
            ->get();
    }

    public function guardarProveedor(array $data): Proveedor
    {
        $proveedor = Proveedor::create([
            'nit' => strtoupper(trim($data['nit'])),
            'razon_social' => trim($data['razon_social']),
            'nombre_comercial' => $data['nombre_comercial'] ?? null,
            'regimen_fiscal' => $data['regimen_fiscal'] ?? 'General IVA',
            'telefono' => $data['telefono'] ?? null,
            'direccion' => $data['direccion'] ?? null,
            'email' => $data['email'] ?? null,
            'activo' => array_key_exists('activo', $data) ? (bool) $data['activo'] : true,
        ]);

        AuditoriaService::log(
            modulo: 'proveedores',
            accion: 'crear',
            tabla: 'proveedores',
            registroId: (string) $proveedor->id,
            datosNuevos: $proveedor->toArray(),
            descripcion: "Proveedor creado: {$proveedor->razon_social} ({$proveedor->nit})"
        );

        return $proveedor;
    }

    public function actualizarProveedor(int $id, array $data): Proveedor
    {
        $proveedor = Proveedor::findOrFail($id);
        $anteriores = $proveedor->toArray();

        $proveedor->fill([
            'nit' => strtoupper(trim($data['nit'])),
            'razon_social' => trim($data['razon_social']),
            'nombre_comercial' => $data['nombre_comercial'] ?? $proveedor->nombre_comercial,
            'regimen_fiscal' => $data['regimen_fiscal'] ?? $proveedor->regimen_fiscal,
            'telefono' => $data['telefono'] ?? $proveedor->telefono,
            'direccion' => $data['direccion'] ?? $proveedor->direccion,
            'email' => $data['email'] ?? $proveedor->email,
            'activo' => array_key_exists('activo', $data) ? (bool) $data['activo'] : $proveedor->activo,
        ]);
        $proveedor->save();

        AuditoriaService::log(
            modulo: 'proveedores',
            accion: 'actualizar',
            tabla: 'proveedores',
            registroId: (string) $proveedor->id,
            datosAnteriores: $anteriores,
            datosNuevos: $proveedor->toArray(),
            descripcion: "Proveedor actualizado: {$proveedor->razon_social}"
        );

        return $proveedor;
    }

    public function toggleProveedor(int $id): Proveedor
    {
        $proveedor = Proveedor::findOrFail($id);
        $anteriores = $proveedor->toArray();
        $proveedor->activo = !$proveedor->activo;
        $proveedor->save();

        AuditoriaService::log(
            modulo: 'proveedores',
            accion: 'actualizar',
            tabla: 'proveedores',
            registroId: (string) $proveedor->id,
            datosAnteriores: $anteriores,
            datosNuevos: $proveedor->toArray(),
            descripcion: 'Proveedor ' . ($proveedor->activo ? 'activado' : 'desactivado') . ": {$proveedor->razon_social}"
        );

        return $proveedor;
    }

    // ==================== 2. IMPORTAR XML FEL SEGURO (ANTI-XXE) ====================

    public function parsearXmlFel(string $xmlContent): array
    {
        $xmlContent = trim($xmlContent);
        if ($xmlContent === '') {
            throw new InvalidArgumentException('El contenido XML está vacío.');
        }

        // Protección estricta anti-XXE: prohibir DOCTYPE / ENTITY
        if (preg_match('/<!(?:DOCTYPE|ENTITY)/i', $xmlContent)) {
            throw new InvalidArgumentException('XML no permitido: contiene declaraciones DOCTYPE/ENTITY por seguridad (XXE).');
        }

        // Limpiar prefijos de namespace (dte:, cfc:, etc.) para lectura uniforme
        $cleanXml = preg_replace('/(<\/?)[a-zA-Z0-9_\-]+:/', '$1', $xmlContent);
        $cleanXml = preg_replace('/\s+xmlns(?::[a-zA-Z0-9_\-]+)?="[^"]*"/', '', (string) $cleanXml);

        $prevUseErrors = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string((string) $cleanXml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
            if ($xml === false) {
                throw new InvalidArgumentException('El archivo no contiene un XML FEL válido.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevUseErrors);
        }

        $datosEmision = $xml->SAT->DTE->DatosEmision ?? $xml->DTE->DatosEmision ?? null;
        if (!$datosEmision) {
            throw new InvalidArgumentException('Estructura XML no reconocida: no se encontró el nodo DatosEmision.');
        }

        $generales = $datosEmision->DatosGenerales?->attributes();
        $fechaRaw = (string) ($generales['FechaHoraEmision'] ?? now()->toDateString());
        $fechaFactura = Carbon::parse($fechaRaw)->toDateString();

        $emisorAttrs = $datosEmision->Emisor?->attributes();
        $nitRaw = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', (string) ($emisorAttrs['NITEmisor'] ?? '')));
        $razonSocial = trim((string) ($emisorAttrs['NombreEmisor'] ?? ''));
        $nombreComercial = trim((string) ($emisorAttrs['NombreComercial'] ?? ''));
        $direccion = trim((string) ($datosEmision->Emisor->DireccionEmisor->Direccion ?? ''));

        $certNode = $xml->SAT->DTE->Certificacion ?? $xml->DTE->Certificacion ?? null;
        $numAuthNode = $certNode->NumeroAutorizacion ?? null;
        $uuidDte = $numAuthNode ? trim((string) $numAuthNode) : '';
        $numAuthAttrs = $numAuthNode?->attributes();
        $serie = $numAuthAttrs ? trim((string) ($numAuthAttrs['Serie'] ?? '')) : '';
        $numeroFactura = $numAuthAttrs ? trim((string) ($numAuthAttrs['Numero'] ?? '')) : '';

        $detalles = [];
        $tieneBien = false;
        $tieneServicio = false;
        $sumaTotal = 0.0;
        $sumaExento = 0.0;

        $items = $datosEmision->Items->Item ?? [];
        foreach ($items as $item) {
            $itemAttrs = $item->attributes();
            $bos = strtoupper((string) ($itemAttrs['BienOServicio'] ?? 'S'));
            $tipo = $bos === 'B' ? 'BIEN' : 'SERVICIO';
            if ($tipo === 'BIEN') {
                $tieneBien = true;
            } else {
                $tieneServicio = true;
            }

            $cantidad = max(0.01, (float) ($item->Cantidad ?? 1));
            $totalLinea = round((float) ($item->Total ?? 0), 2);
            $precioUnit = (float) ($item->PrecioUnitario ?? ($totalLinea / $cantidad));
            if ($totalLinea <= 0) {
                $totalLinea = round($cantidad * $precioUnit, 2);
            }

            $ivaLinea = 0.0;
            if (isset($item->Impuestos->Impuesto)) {
                foreach ($item->Impuestos->Impuesto as $imp) {
                    if (strtoupper((string) ($imp->NombreCorto ?? '')) === 'IVA') {
                        $ivaLinea += (float) ($imp->MontoImpuesto ?? 0);
                    }
                }
            }
            if ($ivaLinea <= 0.0) {
                $sumaExento += $totalLinea;
            }

            $sumaTotal += $totalLinea;
            $detalles[] = [
                'descripcion' => trim((string) ($item->Descripcion ?? 'Producto / Servicio')),
                'tipo' => $tipo,
                'cantidad' => round($cantidad, 2),
                'precio_unitario' => round($precioUnit, 4),
                'subtotal' => $totalLinea,
                'es_depreciable' => false,
                'af_categoria_id' => null,
            ];
        }

        $granTotal = round((float) ($datosEmision->Totales->GranTotal ?? $sumaTotal), 2);
        $ivaTotal = 0.0;
        if (isset($datosEmision->Totales->TotalImpuestos->TotalImpuesto)) {
            foreach ($datosEmision->Totales->TotalImpuestos->TotalImpuesto as $ti) {
                if (strtoupper((string) ($ti->attributes()['NombreCorto'] ?? '')) === 'IVA') {
                    $ivaTotal += (float) ($ti->attributes()['TotalMontoImpuesto'] ?? 0);
                }
            }
        }

        $exento = round($sumaExento, 2);
        $gravado = max(0.0, round($granTotal - $exento, 2));
        if ($ivaTotal <= 0 && $gravado > 0) {
            $base = round($gravado / 1.12, 2);
            $ivaTotal = round($gravado - $base, 2);
        } else {
            $ivaTotal = round($ivaTotal, 2);
            $base = round(max(0.0, $gravado - $ivaTotal), 2);
        }

        $clasificacion = match (true) {
            $tieneBien && $tieneServicio => 'MIXTO',
            $tieneBien => 'BIEN',
            default => 'SERVICIO',
        };

        $proveedorExistente = null;
        if ($nitRaw !== '') {
            $proveedorExistente = Proveedor::whereRaw(
                "REPLACE(REPLACE(UPPER(nit), '-', ''), ' ', '') = ?",
                [$nitRaw]
            )->first();
        }

        return [
            'uuid_dte' => $uuidDte ?: null,
            'serie' => $serie ?: null,
            'numero_factura' => $numeroFactura ?: ($uuidDte ? substr($uuidDte, 0, 12) : ''),
            'fecha_factura' => $fechaFactura,
            'clasificacion' => $clasificacion,
            'base_imponible' => $base,
            'iva' => $ivaTotal,
            'exento' => $exento,
            'total' => $granTotal,
            'emisor' => [
                'nit' => $nitRaw,
                'razon_social' => $razonSocial,
                'nombre_comercial' => $nombreComercial ?: null,
                'direccion' => $direccion ?: null,
            ],
            'proveedor_existente' => $proveedorExistente,
            'detalles' => $detalles,
            'xml_raw' => $xmlContent,
        ];
    }

    // ==================== 3. COMPRAS OPERATIVAS Y PÓLIZAS ====================

    public function registrarCompraOperativa(array $data, ?int $sucursalId = null, ?int $userId = null): CompraOperativa
    {
        $userId = $userId ?? Auth::id();
        $sucursalId = $sucursalId
            ?? Auth::user()?->sucursal_id
            ?? Sucursal::query()->value('id');

        $this->periodoService->asegurarPeriodoAbierto($data['fecha_factura'], $sucursalId);

        $proveedor = Proveedor::findOrFail((int) $data['proveedor_id']);
        $total = 0.0;
        foreach ($data['detalles'] as $d) {
            $total += round((float) $d['cantidad'] * (float) $d['precio_unitario'], 2);
        }
        $total = round($total, 2);
        $exento = round((float) ($data['exento'] ?? 0), 2);
        $gravado = max(0.0, round($total - $exento, 2));
        $base = round($gravado / 1.12, 2);
        $iva = round($gravado - $base, 2);

        $esCredito = $data['condicion_pago'] === 'CREDITO';
        $formaPago = $data['forma_pago'] ?? ($esCredito ? 'credito' : 'efectivo');

        return DB::transaction(function () use ($data, $proveedor, $sucursalId, $userId, $total, $exento, $base, $iva, $esCredito, $formaPago) {
            $compra = CompraOperativa::create([
                'proveedor_id' => $proveedor->id,
                'sucursal_id' => $sucursalId,
                'serie' => $data['serie'] ?? null,
                'numero_factura' => trim((string) $data['numero_factura']),
                'uuid_dte' => $data['uuid_dte'] ?? null,
                'fecha_factura' => $data['fecha_factura'],
                'fecha_vencimiento' => $data['fecha_vencimiento'] ?? ($esCredito
                    ? Carbon::parse($data['fecha_factura'])->addDays(30)->toDateString()
                    : $data['fecha_factura']),
                'condicion_pago' => $data['condicion_pago'],
                'clasificacion' => $data['clasificacion'],
                'forma_pago' => $formaPago,
                'cuenta_bancaria_id' => $data['cuenta_bancaria_id'] ?? null,
                'base_imponible' => $base,
                'iva' => $iva,
                'exento' => $exento,
                'total' => $total,
                'saldo_pendiente' => $esCredito ? $total : 0.00,
                'estado' => $esCredito ? 'PENDIENTE' : 'PAGADA',
                'xml_raw' => $data['xml_raw'] ?? null,
                'usuario_id' => $userId,
            ]);

            $lineasPoliza = [];
            $sumaBaseLineas = 0.0;
            $objetivoBaseTotal = round($base + $exento, 2);
            $countDetalles = count($data['detalles']);

            foreach ($data['detalles'] as $idx => $d) {
                $sub = round((float) $d['cantidad'] * (float) $d['precio_unitario'], 2);
                $esDep = !empty($d['es_depreciable']);
                $cuentaLineaId = !empty($d['cuenta_contable_id'])
                    ? $this->bancoService->validarCuentaDetalle((int) $d['cuenta_contable_id'])->id
                    : $this->resolverCuentaDetalle(
                        $esDep ? ['%mobiliario%', '%equipo%', '%activo%', '%maquinaria%'] : ['%gasto%', '%servicio%', '%compra%', '%varios%']
                    );

                $det = CompraOperativaDetalle::create([
                    'compra_operativa_id' => $compra->id,
                    'descripcion' => trim((string) $d['descripcion']),
                    'tipo' => $d['tipo'],
                    'cantidad' => (float) $d['cantidad'],
                    'precio_unitario' => (float) $d['precio_unitario'],
                    'subtotal' => $sub,
                    'cuenta_contable_id' => $cuentaLineaId,
                    'es_depreciable' => $esDep,
                    'af_categoria_id' => $d['af_categoria_id'] ?? null,
                ]);

                // Costo neto de la línea para contabilidad (ajuste de redondeo en última línea)
                if ($idx === $countDetalles - 1) {
                    $netoLinea = round($objetivoBaseTotal - $sumaBaseLineas, 2);
                } else {
                    $prop = $total > 0 ? ($sub / $total) : 0;
                    $netoLinea = round($objetivoBaseTotal * $prop, 2);
                    $sumaBaseLineas = round($sumaBaseLineas + $netoLinea, 2);
                }

                if ($netoLinea > 0) {
                    $lineasPoliza[] = [
                        'cuenta_contable_id' => $cuentaLineaId,
                        'debe' => $netoLinea,
                        'haber' => 0.00,
                        'detalle' => "Fact {$compra->numero_factura}: {$det->descripcion}",
                        'proveedor_id' => $proveedor->id,
                        'banco_ctb_id' => null,
                    ];
                }

                // Puente automático hacia Bandeja de Activos Fijos Pendientes
                if ($esDep && Schema::hasTable('af_bandeja_pendientes')) {
                    DB::table('af_bandeja_pendientes')->insertOrIgnore([
                        'origen_modulo' => 'COMPRAS_OPERATIVAS',
                        'origen_id' => $compra->id,
                        'origen_linea_id' => $det->id,
                        'fecha_adquisicion' => $compra->fecha_factura->toDateString(),
                        'descripcion' => $det->descripcion,
                        'costo_adquisicion' => round($sub / 1.12, 2),
                        'af_categoria_id' => $det->af_categoria_id,
                        'proveedor_id' => $proveedor->id,
                        'sucursal_id' => $sucursalId,
                        'estado' => 'PENDIENTE',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            // IVA Crédito Fiscal (DEBE)
            if ($iva > 0) {
                $ctaIvaId = $this->resolverCuentaDetalle([
                    '%iva%credito%',
                    '%credito fiscal%',
                    '%iva por cobrar%',
                    '%iva%',
                ]);
                $lineasPoliza[] = [
                    'cuenta_contable_id' => $ctaIvaId,
                    'debe' => $iva,
                    'haber' => 0.00,
                    'detalle' => "IVA Crédito Fiscal Fact {$compra->numero_factura}",
                    'proveedor_id' => $proveedor->id,
                    'banco_ctb_id' => null,
                ];
            }

            // Contrapartida HABER: CxP / Banco / Caja
            $bancoCtbId = null;
            $cajaMovId = null;
            if ($esCredito) {
                $ctaHaberId = $this->resolverCuentaDetalle([
                    '%proveedores%',
                    '%cuentas por pagar%',
                    '%cxp%',
                ]);
            } elseif (!empty($data['cuenta_bancaria_id'])) {
                $banco = CtbBanco::findOrFail((int) $data['cuenta_bancaria_id']);
                $ctaHaberId = (int) $banco->cuenta_contable_id;
                $bancoCtbId = $banco->id;
                $banco->saldo_actual = round((float) $banco->saldo_actual - $total, 2);
                $banco->save();
            } else {
                $ctaHaberId = $this->resolverCuentaDetalle(['%caja general%', '%caja%']);
                if ($formaPago === 'caja' && Schema::hasTable('movimiento_cajas')) {
                    $caja = CajaService::getCajaAbierta($userId, $sucursalId);
                    if ($caja) {
                        $cajaMov = MovimientoCaja::create([
                            'caja_id' => $caja->id,
                            'tipo' => 'decremento',
                            'monto' => $total,
                            'concepto' => "Compra operativa {$compra->numero_factura} - {$proveedor->razon_social}",
                            'estado' => 'aplicado',
                            'user_id' => $userId,
                        ]);
                        $cajaMovId = $cajaMov->id;
                    }
                }
            }

            $lineasPoliza[] = [
                'cuenta_contable_id' => $ctaHaberId,
                'debe' => 0.00,
                'haber' => $total,
                'detalle' => "Fact {$compra->numero_factura} — {$proveedor->razon_social}",
                'proveedor_id' => $proveedor->id,
                'banco_ctb_id' => $bancoCtbId,
            ];

            $monedaId = (int) (Moneda::where('codigo', 'GTQ')->value('id') ?? Moneda::query()->value('id') ?? 1);
            $diario = $this->bancoService->crearPolizaBancaria(
                tipoCodigo: $esCredito ? 'PD' : 'PE',
                tipoOrigen: 'compra',
                fecha: $data['fecha_factura'],
                numeroDocumento: trim(($compra->serie ? $compra->serie . '-' : '') . $compra->numero_factura),
                glosa: "Compra operativa {$compra->numero_factura} ({$proveedor->razon_social})",
                sucursalId: (int) $sucursalId,
                monedaId: $monedaId,
                lineas: $lineasPoliza,
                userId: $userId
            );

            $compra->diario_id = $diario->id;
            $compra->caja_movimiento_id = $cajaMovId;
            $compra->save();

            AuditoriaService::log(
                modulo: 'compras_operativas',
                accion: 'crear',
                tabla: 'compras_operativas',
                registroId: (string) $compra->id,
                datosNuevos: $compra->toArray(),
                descripcion: "Factura operativa {$compra->numero_factura} por Q" . number_format($total, 2)
            );

            return $compra->fresh(['proveedor', 'detalles', 'diario']);
        });
    }

    public function anularCompraOperativa(int $id, string $motivo, ?int $userId = null): CompraOperativa
    {
        $userId = $userId ?? Auth::id();
        $compra = CompraOperativa::with('abonos')->findOrFail($id);

        if ($compra->estado === 'ANULADA') {
            throw new InvalidArgumentException('La factura operativa ya está anulada.');
        }
        if ($compra->abonos->isNotEmpty()) {
            throw new InvalidArgumentException('No se puede anular una factura con abonos CxP registrados.');
        }

        $this->periodoService->asegurarPeriodoAbierto($compra->fecha_factura, $compra->sucursal_id);

        return DB::transaction(function () use ($compra, $motivo, $userId) {
            $anteriores = $compra->toArray();
            $diarioAnulacionId = null;

            if ($compra->diario_id) {
                $diarioOrig = CtbDiario::with('movimientos')->find($compra->diario_id);
                if ($diarioOrig && $diarioOrig->movimientos->isNotEmpty()) {
                    $lineasRev = $diarioOrig->movimientos->map(fn ($m) => [
                        'cuenta_contable_id' => (int) $m->cuenta_contable_id,
                        'debe' => round((float) $m->haber, 2),
                        'haber' => round((float) $m->debe, 2),
                        'detalle' => "ANULACIÓN: {$m->detalle}",
                        'proveedor_id' => $m->proveedor_id,
                        'banco_ctb_id' => $m->banco_ctb_id,
                    ])->values()->all();

                    $diarioRev = $this->bancoService->crearPolizaBancaria(
                        tipoCodigo: 'PD',
                        tipoOrigen: 'ajuste',
                        fecha: $compra->fecha_factura->toDateString(),
                        numeroDocumento: "ANU-{$compra->numero_factura}",
                        glosa: "Anulación factura operativa {$compra->numero_factura}: {$motivo}",
                        sucursalId: (int) ($compra->sucursal_id ?: Sucursal::query()->value('id') ?: 1),
                        monedaId: (int) $diarioOrig->moneda_id,
                        lineas: $lineasRev,
                        userId: $userId
                    );
                    $diarioAnulacionId = $diarioRev->id;
                }
            }

            if ($compra->condicion_pago === 'CONTADO' && $compra->cuenta_bancaria_id) {
                $banco = CtbBanco::find($compra->cuenta_bancaria_id);
                if ($banco) {
                    $banco->saldo_actual = round((float) $banco->saldo_actual + (float) $compra->total, 2);
                    $banco->save();
                }
            }

            $compra->update([
                'estado' => 'ANULADA',
                'saldo_pendiente' => 0.00,
                'motivo_anulacion' => $motivo,
                'diario_anulacion_id' => $diarioAnulacionId,
                'anulado_por' => $userId,
                'anulado_en' => now(),
            ]);

            if (Schema::hasTable('af_bandeja_pendientes')) {
                DB::table('af_bandeja_pendientes')
                    ->where('origen_modulo', 'COMPRAS_OPERATIVAS')
                    ->where('origen_id', $compra->id)
                    ->where('estado', 'PENDIENTE')
                    ->update(['estado' => 'DESCARTADO', 'updated_at' => now()]);
            }

            AuditoriaService::log(
                modulo: 'compras_operativas',
                accion: 'anular',
                tabla: 'compras_operativas',
                registroId: (string) $compra->id,
                datosAnteriores: $anteriores,
                datosNuevos: $compra->toArray(),
                descripcion: "Anulada factura operativa {$compra->numero_factura}: {$motivo}"
            );

            return $compra->fresh(['proveedor', 'diarioAnulacion']);
        });
    }

    // ==================== 4. ABONOS CxP (BANCOS / CAJA) ====================

    public function abonarCxP(int $compraId, array $data, ?int $userId = null): CxpAbono
    {
        $userId = $userId ?? Auth::id();
        $idempotencyKey = trim((string) ($data['idempotency_key'] ?? ''));

        if ($idempotencyKey !== '' && IdempotencyKey::existe($idempotencyKey)) {
            $prev = IdempotencyKey::obtenerResultado($idempotencyKey);
            if (!empty($prev['abono_id'])) {
                return CxpAbono::with(['compra', 'diario'])->findOrFail((int) $prev['abono_id']);
            }
        }

        $compra = CompraOperativa::with('proveedor')->findOrFail($compraId);

        if (!in_array($compra->estado, ['PENDIENTE', 'PARCIAL'], true)) {
            throw new InvalidArgumentException('La factura no tiene saldo pendiente.');
        }

        $this->periodoService->asegurarPeriodoAbierto($data['fecha'], $compra->sucursal_id);

        $monto = round((float) $data['monto'], 2);
        if ($monto > (float) $compra->saldo_pendiente + 0.01) {
            throw new InvalidArgumentException('El abono excede el saldo pendiente de la factura.');
        }

        return DB::transaction(function () use ($compraId, $data, $monto, $userId, $idempotencyKey) {
            $compra = CompraOperativa::with('proveedor')->whereKey($compraId)->lockForUpdate()->firstOrFail();

            if (!in_array($compra->estado, ['PENDIENTE', 'PARCIAL'], true)) {
                throw new InvalidArgumentException('La factura no tiene saldo pendiente.');
            }
            if ($monto > (float) $compra->saldo_pendiente + 0.01) {
                throw new InvalidArgumentException('El abono excede el saldo pendiente de la factura.');
            }

            $ctaCxpId = $this->resolverCuentaDetalle(['%proveedores%', '%cuentas por pagar%', '%cxp%']);
            $formaPago = $data['forma_pago'];
            $bancoMovId = null;
            $cajaMovId = null;
            $diarioId = null;
            $cuentaBancariaId = $data['cuenta_bancaria_id'] ?? null;

            if (in_array($formaPago, ['banco', 'transferencia', 'cheque'], true) && !empty($cuentaBancariaId)) {
                $tipoMov = $formaPago === 'cheque' ? 'CHEQUE' : 'NOTA_DEBITO';
                $numDoc = trim((string) ($data['referencia'] ?? ''));
                if ($numDoc === '') {
                    $banco = CtbBanco::whereKey((int) $cuentaBancariaId)->lockForUpdate()->firstOrFail();
                    $numDoc = $tipoMov === 'CHEQUE'
                        ? (string) ($banco->correlativo_cheque_actual ?: 1)
                        : ('CXP-' . $compra->id . '-' . now()->format('His'));
                }

                $resMov = $this->bancoService->registrarMovimiento([
                    'cuenta_bancaria_id' => (int) $cuentaBancariaId,
                    'tipo' => $tipoMov,
                    'numero_documento' => $numDoc,
                    'fecha' => $data['fecha'],
                    'beneficiario' => $compra->proveedor->razon_social ?? 'Proveedor',
                    'proveedor_id' => $compra->proveedor_id,
                    'concepto' => "Abono CxP Fact {$compra->numero_factura}",
                    'negociable' => false,
                    'monto' => $monto,
                    'detalles' => [[
                        'cuenta_contable_id' => $ctaCxpId,
                        'descripcion' => "Abono CxP Fact {$compra->numero_factura}",
                        'debe' => $monto,
                        'haber' => 0.00,
                        'es_depreciable' => false,
                    ]],
                ], $userId);

                $bancoMov = $resMov['movimiento'];
                $bancoMovId = $bancoMov->id;
                $diarioId = $bancoMov->diario_id;
            } else {
                if ($formaPago === 'caja' && Schema::hasTable('movimiento_cajas')) {
                    $caja = CajaService::getCajaAbierta($userId, $compra->sucursal_id);
                    if (!$caja) {
                        throw new InvalidArgumentException('No hay una caja abierta en la sucursal para registrar el abono desde Caja.');
                    }
                    $cajaMov = MovimientoCaja::create([
                        'caja_id' => $caja->id,
                        'tipo' => 'decremento',
                        'monto' => $monto,
                        'concepto' => "Abono CxP Fact {$compra->numero_factura} - {$compra->proveedor->razon_social}",
                        'estado' => 'aplicado',
                        'user_id' => $userId,
                    ]);
                    $cajaMovId = $cajaMov->id;
                }

                $ctaCajaId = $this->resolverCuentaDetalle(['%caja general%', '%caja%']);
                $monedaId = (int) (Moneda::where('codigo', 'GTQ')->value('id') ?? Moneda::query()->value('id') ?? 1);
                $diario = $this->bancoService->crearPolizaBancaria(
                    tipoCodigo: 'PE',
                    tipoOrigen: 'compra',
                    fecha: $data['fecha'],
                    numeroDocumento: $data['referencia'] ?? ("CXP-{$compra->numero_factura}"),
                    glosa: "Abono CxP Fact {$compra->numero_factura} ({$compra->proveedor->razon_social})",
                    sucursalId: (int) ($compra->sucursal_id ?: Sucursal::query()->value('id') ?: 1),
                    monedaId: $monedaId,
                    lineas: [
                        [
                            'cuenta_contable_id' => $ctaCxpId,
                            'debe' => $monto,
                            'haber' => 0.00,
                            'detalle' => "Abono CxP Fact {$compra->numero_factura}",
                            'proveedor_id' => $compra->proveedor_id,
                        ],
                        [
                            'cuenta_contable_id' => $ctaCajaId,
                            'debe' => 0.00,
                            'haber' => $monto,
                            'detalle' => "Pago en {$formaPago} Fact {$compra->numero_factura}",
                            'proveedor_id' => $compra->proveedor_id,
                        ],
                    ],
                    userId: $userId
                );
                $diarioId = $diario->id;
            }

            $abono = CxpAbono::create([
                'compra_operativa_id' => $compra->id,
                'fecha' => $data['fecha'],
                'forma_pago' => $formaPago,
                'cuenta_bancaria_id' => $cuentaBancariaId,
                'banco_movimiento_id' => $bancoMovId,
                'caja_movimiento_id' => $cajaMovId,
                'referencia' => $data['referencia'] ?? null,
                'monto' => $monto,
                'diario_id' => $diarioId,
                'usuario_id' => $userId,
            ]);

            $nuevoSaldo = round(max(0.0, (float) $compra->saldo_pendiente - $monto), 2);
            $compra->saldo_pendiente = $nuevoSaldo;
            $compra->estado = $nuevoSaldo <= 0.01 ? 'PAGADA' : 'PARCIAL';
            $compra->save();

            if ($idempotencyKey !== '') {
                IdempotencyKey::guardar(
                    $idempotencyKey,
                    'pago',
                    null,
                    null,
                    ['tipo' => 'abono_cxp', 'abono_id' => $abono->id]
                );
            }

            AuditoriaService::log(
                modulo: 'compras_operativas',
                accion: 'abonar_cxp',
                tabla: 'cxp_abonos',
                registroId: (string) $abono->id,
                datosNuevos: $abono->toArray(),
                descripcion: "Abono CxP Q" . number_format($monto, 2) . " a Fact {$compra->numero_factura}"
            );

            return $abono->fresh(['compra', 'diario']);
        });
    }

    // ==================== 5. FEL: NOTAS DE CRÉDITO Y ANULACIÓN DTE ====================

    public function emitirNotaCreditoFel(array $data, ?int $userId = null): FelNotaCredito
    {
        $userId = $userId ?? Auth::id();
        $venta = Venta::with('sucursal')->findOrFail((int) $data['venta_id']);
        $fechaEmision = $data['fecha_emision'] ?? now()->toDateString();

        $this->periodoService->asegurarPeriodoAbierto($fechaEmision, $venta->sucursal_id);

        $maxVenta = max((float) ($venta->total_final ?? 0), (float) ($venta->precio_final ?? 0));
        $monto = round((float) $data['monto'], 2);
        if ($maxVenta > 0 && $monto > $maxVenta + 0.01) {
            throw new InvalidArgumentException("El monto de la Nota de Crédito (Q{$monto}) supera el total de la venta (Q{$maxVenta}).");
        }

        $certificarAhora = array_key_exists('certificar_ahora', $data) ? (bool) $data['certificar_ahora'] : true;
        $certResult = null;
        $errorCert = null;

        if ($certificarAhora) {
            try {
                $certResult = $this->felService->certificarNotaCredito($venta, $monto, $data['motivo'], $fechaEmision);
            } catch (\Throwable $e) {
                $errorCert = $e->getMessage();
            }
        }

        return DB::transaction(function () use ($venta, $data, $fechaEmision, $monto, $certResult, $errorCert, $userId) {
            $ctaDevolucionId = $this->resolverCuentaDetalle(['%devoluci%', '%descuento%', '%venta%', '%ingreso%']);
            $ctaHaberId = $this->resolverCuentaDetalle(['%caja general%', '%caja%', '%cliente%']);
            $monedaId = (int) (Moneda::where('codigo', 'GTQ')->value('id') ?? Moneda::query()->value('id') ?? 1);
            $sucursalId = (int) ($venta->sucursal_id ?: Sucursal::query()->value('id') ?: 1);

            $diario = $this->bancoService->crearPolizaBancaria(
                tipoCodigo: 'PD',
                tipoOrigen: 'venta_prenda',
                fecha: $fechaEmision,
                numeroDocumento: $certResult['numero'] ?? "NCRE-V{$venta->id}",
                glosa: "Nota de Crédito FEL venta {$venta->codigo_venta}: {$data['motivo']}",
                sucursalId: $sucursalId,
                monedaId: $monedaId,
                lineas: [
                    [
                        'cuenta_contable_id' => $ctaDevolucionId,
                        'debe' => $monto,
                        'haber' => 0.00,
                        'detalle' => "NCRE venta {$venta->codigo_venta}",
                    ],
                    [
                        'cuenta_contable_id' => $ctaHaberId,
                        'debe' => 0.00,
                        'haber' => $monto,
                        'detalle' => "Rebaja por Nota de Crédito {$venta->codigo_venta}",
                    ],
                ],
                userId: $userId
            );

            $ncre = FelNotaCredito::create([
                'venta_id' => $venta->id,
                'uuid_original' => $venta->uuid_fel ?: $venta->no_autorizacion,
                'uuid_ncre' => $certResult['uuid'] ?? null,
                'serie_ncre' => $certResult['serie'] ?? null,
                'numero_ncre' => $certResult['numero'] ?? null,
                'fecha_emision' => $fechaEmision,
                'fecha_certificacion' => $certResult['fecha_certificacion'] ?? null,
                'monto' => $monto,
                'motivo' => trim((string) $data['motivo']),
                'xml_certificado' => $certResult['xml'] ?? null,
                'pdf_path' => $certResult['pdf_path'] ?? null,
                'diario_id' => $diario->id,
                'error_certificacion' => $errorCert,
                'estado' => $certResult ? 'CERTIFICADA' : ($errorCert ? 'ERROR' : 'REGISTRADA'),
                'usuario_id' => $userId,
            ]);

            AuditoriaService::log(
                modulo: 'fel',
                accion: 'emitir_ncre',
                tabla: 'fel_notas_credito',
                registroId: (string) $ncre->id,
                datosNuevos: $ncre->toArray(),
                descripcion: "Nota de Crédito FEL ({$ncre->estado}) venta #{$venta->id} por Q" . number_format($monto, 2)
            );

            return $ncre->fresh(['venta', 'diario']);
        });
    }

    public function anularDteVenta(int $ventaId, string $motivo, ?int $userId = null): Venta
    {
        $userId = $userId ?? Auth::id();
        $venta = Venta::with('sucursal')->findOrFail($ventaId);

        if (!$venta->certificada && empty($venta->uuid_fel)) {
            throw new InvalidArgumentException('Esta venta no tiene una factura FEL certificada para anular.');
        }
        if ($venta->fel_anulada) {
            throw new InvalidArgumentException('El DTE de esta venta ya fue anulado formalmente.');
        }

        $fecha = ($venta->fecha_certificacion ?? $venta->fecha_venta ?? now())->toDateString();
        $this->periodoService->asegurarPeriodoAbierto($fecha, $venta->sucursal_id);

        $res = $this->felService->anularFactura($venta, $motivo);
        $anteriores = $venta->toArray();

        $venta->fel_anulada = true;
        $venta->fel_motivo_anulacion = $motivo;
        $venta->fel_anulacion_xml_path = $res['xml_path'] ?? null;
        $venta->fel_anulacion_pdf_path = $res['pdf_path'] ?? null;
        $venta->fel_anulado_por = $userId;
        $venta->fel_anulado_en = now();
        $venta->save();

        AuditoriaService::log(
            modulo: 'fel',
            accion: 'anular_dte',
            tabla: 'ventas',
            registroId: (string) $venta->id,
            datosAnteriores: $anteriores,
            datosNuevos: [
                'fel_anulada' => true,
                'fel_motivo_anulacion' => $motivo,
                'fel_anulacion_xml_path' => $venta->fel_anulacion_xml_path,
                'fel_anulacion_pdf_path' => $venta->fel_anulacion_pdf_path,
            ],
            descripcion: "Anulación formal DTE {$venta->uuid_fel}: {$motivo}"
        );

        return $venta;
    }

    // ==================== 6. RETENCIONES FISCALES (ISR / IVA) ====================

    public function registrarRetencion(array $data, ?int $sucursalId = null, ?int $userId = null): RetencionFiscal
    {
        $userId = $userId ?? Auth::id();
        $sucursalId = $sucursalId
            ?? Auth::user()?->sucursal_id
            ?? Sucursal::query()->value('id');

        $this->periodoService->asegurarPeriodoAbierto($data['fecha'], $sucursalId);

        $base = round((float) $data['base'], 2);
        $porcentaje = round((float) $data['porcentaje'], 2);
        $monto = round($base * ($porcentaje / 100), 2);

        return DB::transaction(function () use ($data, $sucursalId, $userId, $base, $porcentaje, $monto) {
            $ctaRetPorPagar = $this->resolverCuentaDetalle([
                $data['tipo'] === 'ISR' ? '%isr%' : '%iva%reten%',
                '%retencion%',
                '%impuesto%',
                '%proveedores%',
            ]);
            $ctaContra = $this->resolverCuentaDetalle(
                $data['sentido'] === 'PRACTICADA'
                    ? ['%proveedores%', '%cuentas por pagar%', '%caja%']
                    : ['%caja%', '%cliente%'],
                excluirId: $ctaRetPorPagar
            );

            $lineas = $data['sentido'] === 'PRACTICADA'
                ? [
                    ['cuenta_contable_id' => $ctaContra, 'debe' => $monto, 'haber' => 0.00, 'detalle' => "Retención {$data['tipo']} practicada {$data['numero_constancia']}", 'proveedor_id' => $data['proveedor_id'] ?? null],
                    ['cuenta_contable_id' => $ctaRetPorPagar, 'debe' => 0.00, 'haber' => $monto, 'detalle' => "Retención {$data['tipo']} por pagar {$data['numero_constancia']}", 'proveedor_id' => $data['proveedor_id'] ?? null],
                ]
                : [
                    ['cuenta_contable_id' => $ctaRetPorPagar, 'debe' => $monto, 'haber' => 0.00, 'detalle' => "Retención {$data['tipo']} soportada {$data['numero_constancia']}", 'proveedor_id' => $data['proveedor_id'] ?? null],
                    ['cuenta_contable_id' => $ctaContra, 'debe' => 0.00, 'haber' => $monto, 'detalle' => "Constancia {$data['numero_constancia']}", 'proveedor_id' => $data['proveedor_id'] ?? null],
                ];

            $monedaId = (int) (Moneda::where('codigo', 'GTQ')->value('id') ?? Moneda::query()->value('id') ?? 1);
            $diario = $this->bancoService->crearPolizaBancaria(
                tipoCodigo: 'PD',
                tipoOrigen: 'ajuste',
                fecha: $data['fecha'],
                numeroDocumento: $data['numero_constancia'],
                glosa: "Retención {$data['tipo']} ({$data['sentido']}) constancia {$data['numero_constancia']}",
                sucursalId: (int) $sucursalId,
                monedaId: $monedaId,
                lineas: $lineas,
                userId: $userId
            );

            $ret = RetencionFiscal::create([
                'tipo' => $data['tipo'],
                'sentido' => $data['sentido'],
                'proveedor_id' => $data['proveedor_id'] ?? null,
                'compra_operativa_id' => $data['compra_operativa_id'] ?? null,
                'sucursal_id' => $sucursalId,
                'numero_constancia' => trim((string) $data['numero_constancia']),
                'fecha' => $data['fecha'],
                'base' => $base,
                'porcentaje' => $porcentaje,
                'monto' => $monto,
                'observaciones' => $data['observaciones'] ?? null,
                'diario_id' => $diario->id,
                'usuario_id' => $userId,
            ]);

            AuditoriaService::log(
                modulo: 'fiscal',
                accion: 'crear_retencion',
                tabla: 'retenciones_fiscales',
                registroId: (string) $ret->id,
                datosNuevos: $ret->toArray(),
                descripcion: "Retención {$ret->tipo} ({$ret->sentido}) #{$ret->numero_constancia} Q" . number_format($monto, 2)
            );

            return $ret->fresh(['proveedor', 'diario']);
        });
    }

    // ==================== HELPER ====================

    private function resolverCuentaDetalle(array $patrones, ?int $excluirId = null): int
    {
        foreach ($patrones as $like) {
            $id = CtbNomenclatura::where('acepta_movimientos', true)
                ->when($excluirId, fn ($q) => $q->where('id', '!=', $excluirId))
                ->whereRaw('LOWER(nombre_cuenta) LIKE ?', [$like])
                ->orderBy('codigo_cuenta')
                ->value('id');
            if ($id) {
                return (int) $id;
            }
        }

        $fallbackId = CtbNomenclatura::where('acepta_movimientos', true)
            ->when($excluirId, fn ($q) => $q->where('id', '!=', $excluirId))
            ->orderBy('codigo_cuenta')
            ->value('id');

        if (!$fallbackId) {
            throw new InvalidArgumentException('No existe una cuenta contable de detalle configurada para contabilizar esta operación.');
        }

        return (int) $fallbackId;
    }
}
