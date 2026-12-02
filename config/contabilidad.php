<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Configuración del Módulo Contable
    |--------------------------------------------------------------------------
    |
    | Configuración general para el módulo de contabilidad del sistema.
    | Incluye opciones para asientos automáticos, validaciones y más.
    |
    */

    /**
     * Siempre activo. No lee el .env: si alguien pone
     * CONTABILIDAD_AUTO_ASIENTOS=false, la póliza igual se registra.
     */
    'auto_asientos' => true,

    /**
     * Cada operación del día contabiliza, sin interruptor por tipo.
     */
    'auto_asientos_por_operacion' => [
        'desembolso_credito' => true,
        'pago_credito' => true,
        'venta_prenda' => true,
        'compra_directa' => true,
    ],

    /**
     * Requiere aprobación de asientos antes de registrarlos
     */
    'requiere_aprobacion' => false,

    /**
     * Código de moneda por defecto
     */
    'moneda_defecto' => env('CONTABILIDAD_MONEDA', 'GTQ'),

    /**
     * Cuentas del plan cargado en la base (nomenclatura 11101001…).
     * El servicio también acepta el plan anterior (1101.01.001) si esa
     * base todavía lo tiene. No dependen del .env.
     */
    'cuentas' => [
        'caja' => '11101001',
        'caja_general' => '11101001',
        'bancos' => '11102001',
        'creditos_por_cobrar' => '11201001',
        'intereses_por_cobrar' => '11201002',
        'mora_por_cobrar' => '11201003',
        'inventario_prendas_custodia' => '11301001',
        'inventario_prendas_venta' => '11301001',

        'ventas' => '41202001',
        'ingresos_intereses' => '41101001',
        'ingresos_mora' => '41101005',
        'ingresos_comisiones' => '41101002',
        'ingresos_venta_prendas' => '41202001',

        'costo_prendas_vendidas' => '5101',
    ],

    /**
     * Configuración de tipos de póliza por defecto
     */
    'tipos_poliza' => [
        'ingreso' => 'PI',
        'egreso' => 'PE',
        'diario' => 'PD',
        'cheque' => 'PC',
        'transferencia' => 'PT',
    ],

    /**
     * Validaciones
     */
    'validaciones' => [
        // Validar que el asiento cuadre (debe = haber)
        'validar_cuadre' => true,

        // No permitir asientos en periodos cerrados
        'validar_periodo_abierto' => false,

        // Validar que las cuentas acepten movimientos
        'validar_cuentas_movimiento' => true,
    ],

    /**
     * Logging
     */
    'log_asientos' => env('CONTABILIDAD_LOG', true),

    /**
     * Configuración de numeración de comprobantes
     */
    'numeracion' => [
        // Prefijo por tipo de póliza
        'prefijos' => [
            'PI' => 'PI',
            'PE' => 'PE',
            'PD' => 'PD',
            'PC' => 'PC',
            'PT' => 'PT',
        ],

        // Formato: PREFIJO-AÑO-NÚMERO
        'formato' => '{prefijo}-{anio}-{numero}',

        // Longitud de número (con ceros a la izquierda)
        'longitud_numero' => 6,

        // Reiniciar numeración cada año
        'reiniciar_anual' => true,
    ],
];
