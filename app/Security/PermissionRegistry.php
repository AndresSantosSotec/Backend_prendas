<?php

namespace App\Security;

use App\Models\Permission;
use App\Models\Security\PermisoDato;

/**
 * Fuente única de verdad en código para roles del sistema, catálogo de permisos,
 * niveles mutuamente excluyentes (0/1/2/3), aliases legacy y reglas de segregación.
 */
class PermissionRegistry
{
    /**
     * Mapa de aliases legacy (modulo.accion) -> clave canónica.
     */
    public const ALIASES = [
        'bancos.reimprimir_cheque' => 'bancos.cheques.reimprimir',
        'bancos.anular_cheque' => 'bancos.cheques.anular',
        'creditos.editar_tasa_interes' => 'creditos.modificar_interes',
        'activos_fijos.depreciar' => 'activos.ejecutar_depreciacion',
        'activos_fijos.baja' => 'activos.baja_activo',
        'bancos.asignar_usuarios_agencia' => 'bancos.asignar_usuarios',
        'bancos.asignar_usuarios_general' => 'bancos.asignar_usuarios',
        'bancos.asignar_transferencias_agencia' => 'bancos.asignar_transferencias',
        'bancos.asignar_transferencias_general' => 'bancos.asignar_transferencias',
        'compras_operativas.fel_anular' => 'fel.anular_dte',
        'compras_operativas.fel_ncre' => 'fel.emitir_nota_credito',
        'boveda.anular' => 'boveda.anular_movimiento',
        'contabilidad.crear' => 'contabilidad.crear_partida',
    ];

    /**
     * Mapa de aliases legacy -> nivel equivalente para migración/backfill.
     */
    public const ALIAS_LEVELS = [
        'bancos.asignar_usuarios_agencia' => 1,
        'bancos.asignar_usuarios_general' => 2,
        'bancos.asignar_transferencias_agencia' => 1,
        'bancos.asignar_transferencias_general' => 2,
    ];

    /**
     * Conflictos de segregación de funciones (bidireccionales al evaluar).
     */
    public const CONFLICTOS_SEGREGACION = [
        'cobros.realizar' => ['recibos.anular', 'creditos.anular_recibo'],
        'recibos.anular' => ['cobros.realizar'],
        'creditos.anular_recibo' => ['cobros.realizar'],
        'nominas.aplicar_pagos' => ['nominas.aprobar_planilla'],
        'nominas.procesar' => ['nominas.aprobar_planilla'],
        'nominas.aprobar_planilla' => ['nominas.aplicar_pagos', 'nominas.procesar'],
        'bancos.movimientos' => ['bancos.conciliar'],
        'bancos.conciliar' => ['bancos.movimientos'],
        'compras_operativas.crear' => ['compras_operativas.cxp_abonar'],
        'compras_operativas.cxp_abonar' => ['compras_operativas.crear'],
    ];

    /**
     * Nombres legibles de módulos / grupos.
     */
    private const GRUPOS_MODULO = [
        'dashboard' => 'General',
        'clientes' => 'Operación Prendaria',
        'simulador' => 'Operación Prendaria',
        'creditos' => 'Operación Prendaria',
        'refrendos' => 'Operación Prendaria',
        'prendas' => 'Operación Prendaria',
        'transferencias' => 'Operación Prendaria',
        'compras' => 'Operación Prendaria',
        'ventas' => 'Operación Prendaria',
        'cotizaciones' => 'Operación Prendaria',
        'caja' => 'Caja y Bóveda',
        'boveda' => 'Caja y Bóveda',
        'cobros' => 'Operación Prendaria',
        'recibos' => 'Caja y Bóveda',
        'historial' => 'Operación Prendaria',
        'otros_gastos' => 'Finanzas y Tesorería',
        'bancos' => 'Finanzas y Tesorería',
        'proveedores' => 'Finanzas y Tesorería',
        'compras_operativas' => 'Finanzas y Tesorería',
        'fel' => 'Finanzas y Tesorería',
        'activos_fijos' => 'Finanzas y Tesorería',
        'nominas' => 'Finanzas y Tesorería',
        'contabilidad' => 'Finanzas y Tesorería',
        'cumplimiento' => 'Gestión y Cumplimiento',
        'metas' => 'Gestión y Cumplimiento',
        'reportes' => 'Gestión y Cumplimiento',
        'sucursales' => 'Administración',
        'categorias_productos' => 'Administración',
        'planes_interes' => 'Administración',
        'gastos' => 'Administración',
        'usuarios' => 'Administración',
        'seguridad' => 'Administración',
        'auditoria' => 'Administración',
        'migracion' => 'Administración',
        'tickets' => 'Administración',
    ];

    /**
     * Roles base del sistema (es_sistema = true).
     */
    public static function rolesSistema(): array
    {
        return [
            'superadmin' => [
                'slug' => 'superadmin',
                'nombre' => 'Super Administrador',
                'descripcion' => 'Control total de la instancia, auditoría y gestión de módulos.',
                'es_sistema' => true,
                'aliases' => [],
            ],
            'administrador' => [
                'slug' => 'administrador',
                'nombre' => 'Administrador',
                'descripcion' => 'Administración integral en todos los módulos activos de la instancia.',
                'es_sistema' => true,
                'aliases' => ['admin', 'admin_empresa'],
            ],
            'supervisor' => [
                'slug' => 'supervisor',
                'nombre' => 'Supervisor / Gerente de Sucursal',
                'descripcion' => 'Supervisión, aprobaciones, anulaciones controladas y reportes de su sucursal.',
                'es_sistema' => true,
                'aliases' => ['gerente', 'gerente_sucursal'],
            ],
            'tasador' => [
                'slug' => 'tasador',
                'nombre' => 'Valuador / Tasador',
                'descripcion' => 'Clientes, simulador, tasación y seguimiento de su cartera.',
                'es_sistema' => true,
                'aliases' => ['valuador', 'valuador_asesor'],
            ],
            'cajero' => [
                'slug' => 'cajero',
                'nombre' => 'Cajero',
                'descripcion' => 'Apertura/cierre de caja, cobros, recibos, ventas POS y movimientos operativos.',
                'es_sistema' => true,
                'aliases' => ['cashier'],
            ],
            'vendedor' => [
                'slug' => 'vendedor',
                'nombre' => 'Vendedor',
                'descripcion' => 'Ventas de vitrina, apartados, planes de pago y cotizaciones.',
                'es_sistema' => true,
                'aliases' => ['seller'],
            ],
            'bodeguero_custodia' => [
                'slug' => 'bodeguero_custodia',
                'nombre' => 'Bodeguero / Custodia',
                'descripcion' => 'Inventario de prendas, galería, ubicaciones en bóveda y transferencias.',
                'es_sistema' => true,
                'aliases' => ['bodeguero'],
            ],
            'contador' => [
                'slug' => 'contador',
                'nombre' => 'Contador',
                'descripcion' => 'Contabilidad, conciliaciones, bancos, compras/CxP, activos fijos, nóminas y fiscal.',
                'es_sistema' => true,
                'aliases' => ['accountant'],
            ],
            'cumplimiento_auditor' => [
                'slug' => 'cumplimiento_auditor',
                'nombre' => 'Cumplimiento / Auditor',
                'descripcion' => 'Solo lectura operativa + módulo IVE/PLA, alertas y auditoría.',
                'es_sistema' => true,
                'aliases' => ['auditor', 'cumplimiento'],
            ],
        ];
    }

    /**
     * Normaliza un nombre de rol o alias al slug canónico.
     */
    public static function normalizarRolSlug(?string $rol): string
    {
        $slug = strtolower(trim((string) $rol));
        if ($slug === '') {
            return 'cajero';
        }

        $roles = self::rolesSistema();
        if (isset($roles[$slug])) {
            return $slug;
        }

        foreach ($roles as $canonical => $def) {
            if (in_array($slug, $def['aliases'], true)) {
                return $canonical;
            }
        }

        return $slug;
    }

    /**
     * Normaliza un par (modulo, accion) o clave string a su clave canónica.
     */
    public static function normalizarClave(string $moduloOrKey, ?string $accion = null): string
    {
        $key = ($accion !== null && $accion !== '')
            ? strtolower(trim($moduloOrKey)) . '.' . strtolower(trim($accion))
            : strtolower(trim($moduloOrKey));

        return self::ALIASES[$key] ?? $key;
    }

    /**
     * Tipos válidos para permisos de acceso a datos (Capa 4).
     */
    public static function tiposPermisoDatos(): array
    {
        return PermisoDato::TIPOS_VALIDOS;
    }

    /**
     * Catálogo canónico completo indexado por key.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function catalogo(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $items = [];
        $orden = 10;

        // 1. Incluir todos los permisos existentes de Permission::$permisosPorModulo
        foreach (Permission::$permisosPorModulo as $modulo => $acciones) {
            foreach ($acciones as $accion) {
                $rawKey = "{$modulo}.{$accion}";
                // Omitir keys que se mapean explícitamente como permisos especiales con niveles abajo
                if (isset(self::ALIASES[$rawKey])) {
                    continue;
                }

                $esOptIn = in_array($accion, Permission::$permisosOptIn[$modulo] ?? [], true);
                $tipo = in_array($accion, ['ver', 'usar'], true)
                    ? 'menu'
                    : (str_contains($accion, 'anular') || str_contains($accion, 'forzar') || str_contains($accion, 'reabrir') || str_contains($accion, 'cerrar_mes') || str_contains($accion, 'editar_mora') || str_contains($accion, 'editar_fecha')
                        ? 'especial'
                        : 'accion');

                $defaultRoles = self::resolverDefaultRoles($modulo, $accion, $esOptIn);

                $items[$rawKey] = [
                    'key' => $rawKey,
                    'modulo_key' => $modulo,
                    'grupo' => self::GRUPOS_MODULO[$modulo] ?? 'General',
                    'tipo' => $tipo,
                    'label' => self::etiquetaLegible($modulo, $accion),
                    'descripcion' => self::descripcionLegible($modulo, $accion),
                    'niveles_validos' => [1],
                    'descripciones_niveles' => ['1' => 'Permitido según alcance del usuario/sucursal'],
                    'default_roles' => $defaultRoles,
                    'conflictos_segregacion' => self::CONFLICTOS_SEGREGACION[$rawKey] ?? [],
                    'es_opt_in' => $esOptIn,
                    'orden' => $orden,
                ];
                $orden += 10;
            }
        }

        // 2. Permisos Especiales con Niveles Mutuamente Excluyentes (0 / 1 / 2 / 3)
        $especiales = self::definicionEspeciales();
        foreach ($especiales as $key => $def) {
            $items[$key] = [
                'key' => $key,
                'modulo_key' => $def['modulo_key'],
                'grupo' => self::GRUPOS_MODULO[$def['modulo_key']] ?? ($def['grupo'] ?? 'Especiales'),
                'tipo' => 'especial',
                'label' => $def['label'],
                'descripcion' => $def['descripcion'],
                'niveles_validos' => $def['niveles_validos'],
                'descripciones_niveles' => $def['descripciones_niveles'],
                'default_roles' => $def['default_roles'],
                'conflictos_segregacion' => self::CONFLICTOS_SEGREGACION[$key] ?? ($def['conflictos_segregacion'] ?? []),
                'es_opt_in' => (bool) ($def['es_opt_in'] ?? false),
                'orden' => $def['orden'] ?? $orden,
            ];
            $orden += 10;
        }

        $cache = $items;
        return $cache;
    }

    /**
     * Definición completa de Permisos Especiales de DigiPrenda con niveles 1 / 2 / 3.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function definicionEspeciales(): array
    {
        return [
            // === Caja / Bóveda ===
            'caja.editar_fecha_apertura' => [
                'modulo_key' => 'caja',
                'label' => 'Editar fecha de apertura de caja',
                'descripcion' => 'Permite elegir una fecha personalizada al aperturar caja (opt-in estricto).',
                'niveles_validos' => [1],
                'descripciones_niveles' => ['1' => 'Permitido (requiere asignación explícita)'],
                'default_roles' => [],
                'es_opt_in' => true,
            ],
            'caja.reabrir' => [
                'modulo_key' => 'caja',
                'label' => 'Reabrir caja cerrada',
                'descripcion' => 'Permite reabrir un turno de caja ya cerrado.',
                'niveles_validos' => [1, 2, 3],
                'descripciones_niveles' => [
                    '1' => 'Propia caja',
                    '2' => 'Cajas de su sucursal',
                    '3' => 'Todas las sucursales',
                ],
                'default_roles' => ['superadmin' => 3, 'administrador' => 3, 'supervisor' => 2],
            ],
            'caja.aprobar_fondeos' => [
                'modulo_key' => 'caja',
                'label' => 'Aprobar fondeos y traslados',
                'descripcion' => 'Permite aprobar fondeos o envíos entre Caja y Bóveda.',
                'niveles_validos' => [1, 2],
                'descripciones_niveles' => [
                    '1' => 'Propia sucursal',
                    '2' => 'Todas las sucursales',
                ],
                'default_roles' => ['superadmin' => 2, 'administrador' => 2, 'supervisor' => 1],
            ],
            'caja.ver_movimientos_boveda' => [
                'modulo_key' => 'caja',
                'label' => 'Ver movimientos de bóveda',
                'descripcion' => 'Visualiza traslados y movimientos vinculados a bóveda.',
                'niveles_validos' => [1, 2],
                'descripciones_niveles' => [
                    '1' => 'Propia sucursal',
                    '2' => 'Todas las sucursales',
                ],
                'default_roles' => ['superadmin' => 2, 'administrador' => 2, 'supervisor' => 1, 'contador' => 2],
            ],
            'caja.consolidacion' => [
                'modulo_key' => 'caja',
                'label' => 'Consolidación de cajas y bóvedas',
                'descripcion' => 'Acceso a la consolidación de efectivo entre agencias.',
                'niveles_validos' => [1, 2],
                'descripciones_niveles' => [
                    '1' => 'Propia sucursal',
                    '2' => 'Todas las sucursales',
                ],
                'default_roles' => ['superadmin' => 2, 'administrador' => 2, 'supervisor' => 1, 'contador' => 2],
            ],

            // === Créditos / Empeños ===
            'creditos.modificar_interes' => [
                'modulo_key' => 'creditos',
                'label' => 'Modificar tasa de interés (%)',
                'descripcion' => 'Permite modificar la tasa de interés al configurar créditos prendarios.',
                'niveles_validos' => [1],
                'descripciones_niveles' => ['1' => 'Permitido al crear o editar crédito'],
                'default_roles' => ['superadmin' => 1, 'administrador' => 1],
            ],
            'creditos.condonar_mora' => [
                'modulo_key' => 'creditos',
                'label' => 'Condonar mora o recargos',
                'descripcion' => 'Permite exonerar parcial o totalmente intereses moratorios.',
                'niveles_validos' => [1, 2],
                'descripciones_niveles' => [
                    '1' => 'Hasta su sucursal con justificación',
                    '2' => 'Global en todas las sucursales',
                ],
                'default_roles' => ['superadmin' => 2, 'administrador' => 2, 'supervisor' => 1],
            ],
            'creditos.desembolso_mixto' => [
                'modulo_key' => 'creditos',
                'label' => 'Desembolso múltiple / mixto',
                'descripcion' => 'Permite desembolsar créditos combinando efectivo, cheques y transferencia.',
                'niveles_validos' => [1],
                'descripciones_niveles' => ['1' => 'Permitido en su sucursal'],
                'default_roles' => ['superadmin' => 1, 'administrador' => 1, 'supervisor' => 1, 'cajero' => 1],
            ],
            'creditos.reestructurar' => [
                'modulo_key' => 'creditos',
                'label' => 'Reestructurar plan de pagos',
                'descripcion' => 'Permite renegociar capital, tasa, plazo y cuotas de un crédito vigente.',
                'niveles_validos' => [1, 2],
                'descripciones_niveles' => [
                    '1' => 'Créditos de su sucursal',
                    '2' => 'Créditos de todas las sucursales',
                ],
                'default_roles' => ['superadmin' => 2, 'administrador' => 2, 'supervisor' => 1],
            ],
            'creditos.reimprimir_recibo' => [
                'modulo_key' => 'creditos',
                'label' => 'Reimprimir recibos de crédito',
                'descripcion' => 'Reimpresión de comprobantes y recibos emitidos de pagos.',
                'niveles_validos' => [1, 2, 3],
                'descripciones_niveles' => [
                    '1' => 'Propios recibos',
                    '2' => 'Toda su sucursal',
                    '3' => 'Todas las sucursales',
                ],
                'default_roles' => ['superadmin' => 3, 'administrador' => 3, 'supervisor' => 2, 'cajero' => 1, 'contador' => 3],
            ],
            'creditos.editar_recibo' => [
                'modulo_key' => 'creditos',
                'label' => 'Editar recibos de crédito',
                'descripcion' => 'Modificación controlada de datos de comprobante en mes abierto.',
                'niveles_validos' => [1, 2, 3],
                'descripciones_niveles' => [
                    '1' => 'Propios recibos',
                    '2' => 'Toda su sucursal',
                    '3' => 'Todas las sucursales',
                ],
                'default_roles' => ['superadmin' => 3, 'administrador' => 3, 'supervisor' => 2],
            ],
            'creditos.anular_recibo' => [
                'modulo_key' => 'creditos',
                'label' => 'Anular recibos de crédito',
                'descripcion' => 'Anula un recibo/pago revertiendo saldos y movimiento de caja.',
                'niveles_validos' => [1, 2, 3],
                'descripciones_niveles' => [
                    '1' => 'Propios recibos',
                    '2' => 'Toda su sucursal',
                    '3' => 'Todas las sucursales',
                ],
                'default_roles' => ['superadmin' => 3, 'administrador' => 3, 'supervisor' => 2],
                'conflictos_segregacion' => ['cobros.realizar'],
            ],

            // === Prendas / Remates ===
            'prendas.autorizar_transferencia' => [
                'modulo_key' => 'prendas',
                'label' => 'Autorizar transferencias de prendas',
                'descripcion' => 'Permite autorizar o rechazar envíos inter-sucursal.',
                'niveles_validos' => [1, 2],
                'descripciones_niveles' => [
                    '1' => 'Propia sucursal',
                    '2' => 'Todas las sucursales',
                ],
                'default_roles' => ['superadmin' => 2, 'administrador' => 2, 'supervisor' => 1, 'bodeguero_custodia' => 1],
            ],
            'prendas.ejecutar_remate' => [
                'modulo_key' => 'prendas',
                'label' => 'Ejecutar remates / adjudicación',
                'descripcion' => 'Permite pasar prendas vencidas a inventario de venta/remate.',
                'niveles_validos' => [1, 2],
                'descripciones_niveles' => [
                    '1' => 'Propia sucursal',
                    '2' => 'Todas las sucursales',
                ],
                'default_roles' => ['superadmin' => 2, 'administrador' => 2, 'supervisor' => 1],
            ],
            'prendas.ajustar_avaluo' => [
                'modulo_key' => 'prendas',
                'label' => 'Ajustar avalúo / tasación',
                'descripcion' => 'Permite modificar el valor de tasación registrado de una prenda.',
                'niveles_validos' => [1],
                'descripciones_niveles' => ['1' => 'Permitido con auditoría'],
                'default_roles' => ['superadmin' => 1, 'administrador' => 1, 'tasador' => 1],
            ],

            // === Bancos ===
            'bancos.cheques.reimprimir' => [
                'modulo_key' => 'bancos',
                'label' => 'Reimprimir cheques emitidos',
                'descripcion' => 'Permite volver a imprimir vouchers de cheques ya emitidos.',
                'niveles_validos' => [1],
                'descripciones_niveles' => ['1' => 'Permitido con bitácora'],
                'default_roles' => ['superadmin' => 1, 'administrador' => 1, 'contador' => 1],
            ],
            'bancos.cheques.reponer' => [
                'modulo_key' => 'bancos',
                'label' => 'Reponer cheque dañado',
                'descripcion' => 'Anula el cheque físico dañado y emite un nuevo correlativo sin anular el crédito.',
                'niveles_validos' => [1],
                'descripciones_niveles' => ['1' => 'Permitido en mes abierto'],
                'default_roles' => ['superadmin' => 1, 'administrador' => 1, 'contador' => 1],
            ],
            'bancos.cheques.anular' => [
                'modulo_key' => 'bancos',
                'label' => 'Anular cheques',
                'descripcion' => 'Anula cheques preservando correlativo en Q 0.00 en mes abierto.',
                'niveles_validos' => [1, 2],
                'descripciones_niveles' => [
                    '1' => 'Cheques de su sucursal',
                    '2' => 'Cheques de todas las sucursales',
                ],
                'default_roles' => ['superadmin' => 2, 'administrador' => 2, 'contador' => 2],
            ],
            'bancos.asignar_usuarios' => [
                'modulo_key' => 'bancos',
                'label' => 'Asignar cheques a usuarios / agencias',
                'descripcion' => 'Controla si puede asignar cheques a usuarios de su sucursal o de cualquier agencia.',
                'niveles_validos' => [1, 2],
                'descripciones_niveles' => [
                    '1' => 'Usuarios activos de su propia agencia',
                    '2' => 'Cualquier agencia o usuario activo',
                ],
                'default_roles' => ['superadmin' => 2, 'administrador' => 2, 'contador' => 2],
            ],
            'bancos.asignar_transferencias' => [
                'modulo_key' => 'bancos',
                'label' => 'Asignar depósitos y transferencias',
                'descripcion' => 'Controla si puede asignar depósitos/transferencias a su sucursal o global.',
                'niveles_validos' => [1, 2],
                'descripciones_niveles' => [
                    '1' => 'Usuarios activos de su propia agencia',
                    '2' => 'Cualquier agencia o usuario activo',
                ],
                'default_roles' => ['superadmin' => 2, 'administrador' => 2, 'contador' => 2],
            ],

            // === Contabilidad / Fiscal ===
            'contabilidad.editar_partidas' => [
                'modulo_key' => 'contabilidad',
                'label' => 'Editar partidas contables',
                'descripcion' => 'Modificación de asientos contables en meses abiertos.',
                'niveles_validos' => [1, 2],
                'descripciones_niveles' => [
                    '1' => 'Partidas de su sucursal',
                    '2' => 'Partidas de todas las sucursales',
                ],
                'default_roles' => ['superadmin' => 2, 'administrador' => 2, 'contador' => 2],
            ],
            'contabilidad.cerrar_mes' => [
                'modulo_key' => 'contabilidad',
                'label' => 'Cerrar mes contable',
                'descripcion' => 'Bloquea crear, editar o anular movimientos del período en todo el sistema.',
                'niveles_validos' => [1],
                'descripciones_niveles' => ['1' => 'Permitido cierre mensual'],
                'default_roles' => ['superadmin' => 1, 'administrador' => 1, 'contador' => 1],
            ],
            'contabilidad.reabrir_mes' => [
                'modulo_key' => 'contabilidad',
                'label' => 'Reabrir mes contable',
                'descripcion' => 'Reabre un período previamente cerrado con motivo auditado.',
                'niveles_validos' => [1],
                'descripciones_niveles' => ['1' => 'Permitido reapertura auditada'],
                'default_roles' => ['superadmin' => 1, 'administrador' => 1],
            ],
            'fel.anular_dte' => [
                'modulo_key' => 'compras_operativas',
                'label' => 'Anular DTE FEL (SAT)',
                'descripcion' => 'Anulación formal de factura electrónica ante el certificador.',
                'niveles_validos' => [1, 2],
                'descripciones_niveles' => [
                    '1' => 'DTE de su sucursal',
                    '2' => 'DTE de todas las sucursales',
                ],
                'default_roles' => ['superadmin' => 2, 'administrador' => 2, 'contador' => 2],
            ],
            'fel.emitir_nota_credito' => [
                'modulo_key' => 'compras_operativas',
                'label' => 'Emitir Nota de Crédito FEL (NCRE)',
                'descripcion' => 'Emisión de DTE NCRE vinculada a una factura de venta.',
                'niveles_validos' => [1, 2],
                'descripciones_niveles' => [
                    '1' => 'Facturas de su sucursal',
                    '2' => 'Facturas de todas las sucursales',
                ],
                'default_roles' => ['superadmin' => 2, 'administrador' => 2, 'contador' => 2],
            ],

            // === Nóminas / Activos Fijos ===
            'nominas.aplicar_pagos' => [
                'modulo_key' => 'nominas',
                'label' => 'Aplicar pagos de nómina',
                'descripcion' => 'Calcula y aplica planillas individuales o masivas.',
                'niveles_validos' => [1],
                'descripciones_niveles' => ['1' => 'Permitido en períodos abiertos'],
                'default_roles' => ['superadmin' => 1, 'administrador' => 1, 'contador' => 1],
                'conflictos_segregacion' => ['nominas.aprobar_planilla'],
            ],
            'nominas.aprobar_planilla' => [
                'modulo_key' => 'nominas',
                'label' => 'Aprobar planilla de nómina',
                'descripcion' => 'Autoriza la planilla antes de contabilizar o dispersar.',
                'niveles_validos' => [1],
                'descripciones_niveles' => ['1' => 'Permitido aprobar planilla'],
                'default_roles' => ['superadmin' => 1, 'administrador' => 1],
                'conflictos_segregacion' => ['nominas.aplicar_pagos', 'nominas.procesar'],
            ],
            'nominas.anular_pagos' => [
                'modulo_key' => 'nominas',
                'label' => 'Anular pagos de nómina',
                'descripcion' => 'Revierte recibos/pagos de nómina y restaura saldos de préstamos.',
                'niveles_validos' => [1],
                'descripciones_niveles' => ['1' => 'Permitido en períodos abiertos'],
                'default_roles' => ['superadmin' => 1, 'administrador' => 1],
            ],
            'nominas.reabrir_periodo' => [
                'modulo_key' => 'nominas',
                'label' => 'Reabrir período de nómina',
                'descripcion' => 'Reabre un período de planilla cerrado para correcciones.',
                'niveles_validos' => [1],
                'descripciones_niveles' => ['1' => 'Permitido con auditoría'],
                'default_roles' => ['superadmin' => 1, 'administrador' => 1],
            ],
            'activos.ejecutar_depreciacion' => [
                'modulo_key' => 'activos_fijos',
                'label' => 'Ejecutar depreciación',
                'descripcion' => 'Ejecuta y contabiliza la depreciación periódica de activos fijos.',
                'niveles_validos' => [1],
                'descripciones_niveles' => ['1' => 'Permitido contabilizar depreciación'],
                'default_roles' => ['superadmin' => 1, 'administrador' => 1, 'contador' => 1],
            ],
            'activos.baja_activo' => [
                'modulo_key' => 'activos_fijos',
                'label' => 'Dar de baja activo fijo',
                'descripcion' => 'Registra la baja definitiva con póliza de utilidad o pérdida.',
                'niveles_validos' => [1],
                'descripciones_niveles' => ['1' => 'Permitido dar de baja activos'],
                'default_roles' => ['superadmin' => 1, 'administrador' => 1, 'contador' => 1],
            ],

            // === Reportes (Alcance) ===
            'reportes.alcance_cartera' => [
                'modulo_key' => 'reportes',
                'label' => 'Alcance en reporte de Cartera',
                'descripcion' => 'Define qué nivel de datos puede consultar en reportes de cartera.',
                'niveles_validos' => [1, 2, 3],
                'descripciones_niveles' => [
                    '1' => 'Solo su cartera / usuario',
                    '2' => 'Toda su sucursal',
                    '3' => 'Todas las sucursales',
                ],
                'default_roles' => ['superadmin' => 3, 'administrador' => 3, 'contador' => 3, 'supervisor' => 2, 'cumplimiento_auditor' => 3],
            ],
            'reportes.alcance_ingresos' => [
                'modulo_key' => 'reportes',
                'label' => 'Alcance en reporte de Ingresos',
                'descripcion' => 'Define qué nivel de datos puede consultar en reportes de ingresos y cobros.',
                'niveles_validos' => [1, 2, 3],
                'descripciones_niveles' => [
                    '1' => 'Solo sus ingresos',
                    '2' => 'Toda su sucursal',
                    '3' => 'Todas las sucursales',
                ],
                'default_roles' => ['superadmin' => 3, 'administrador' => 3, 'contador' => 3, 'supervisor' => 2, 'cumplimiento_auditor' => 3],
            ],
            'reportes.alcance_mora' => [
                'modulo_key' => 'reportes',
                'label' => 'Alcance en reporte de Mora',
                'descripcion' => 'Define qué nivel de datos puede consultar en reportes de mora y vencidos.',
                'niveles_validos' => [1, 2, 3],
                'descripciones_niveles' => [
                    '1' => 'Solo su cartera en mora',
                    '2' => 'Toda su sucursal',
                    '3' => 'Todas las sucursales',
                ],
                'default_roles' => ['superadmin' => 3, 'administrador' => 3, 'contador' => 3, 'supervisor' => 2, 'cumplimiento_auditor' => 3],
            ],
            'reportes.alcance_desembolsos' => [
                'modulo_key' => 'reportes',
                'label' => 'Alcance en reporte de Desembolsos',
                'descripcion' => 'Define qué nivel de datos puede consultar en reportes de desembolsos.',
                'niveles_validos' => [1, 2, 3],
                'descripciones_niveles' => [
                    '1' => 'Solo sus desembolsos',
                    '2' => 'Toda su sucursal',
                    '3' => 'Todas las sucursales',
                ],
                'default_roles' => ['superadmin' => 3, 'administrador' => 3, 'contador' => 3, 'supervisor' => 2, 'cumplimiento_auditor' => 3],
            ],
        ];
    }

    /**
     * Resuelve los roles por defecto (rol => nivel) para un permiso base existente.
     *
     * @return array<string, int>
     */
    private static function resolverDefaultRoles(string $modulo, string $accion, bool $esOptIn): array
    {
        if ($esOptIn) {
            return [];
        }

        $roles = [];
        // superadmin y administrador reciben todo excepto opt-in
        $roles['superadmin'] = 1;
        if (!in_array($modulo, ['auditoria', 'seguridad'], true)) {
            $roles['administrador'] = 1;
        }

        foreach (Permission::$permisosPorRol as $rol => $def) {
            if ($def === '*' || !is_array($def)) {
                continue;
            }
            if (in_array($accion, $def[$modulo] ?? [], true)) {
                $roles[$rol] = 1;
            }
        }

        // Plantillas para los 2 nuevos roles del sistema
        $bodeguero = [
            'dashboard' => ['ver'],
            'prendas' => ['ver', 'editar', 'cambiar_estado'],
            'transferencias' => ['ver', 'crear'],
            'boveda' => ['ver', 'movimientos'],
            'categorias_productos' => ['ver'],
            'historial' => ['ver'],
        ];
        if (in_array($accion, $bodeguero[$modulo] ?? [], true)) {
            $roles['bodeguero_custodia'] = 1;
        }

        $auditor = [
            'dashboard' => ['ver'],
            'clientes' => ['ver'],
            'creditos' => ['ver'],
            'prendas' => ['ver'],
            'ventas' => ['ver'],
            'compras' => ['ver'],
            'caja' => ['ver_movimientos'],
            'boveda' => ['ver', 'reportes'],
            'recibos' => ['ver'],
            'historial' => ['ver'],
            'otros_gastos' => ['ver'],
            'contabilidad' => ['ver', 'reportes', 'asientos'],
            'bancos' => ['ver', 'reportes'],
            'compras_operativas' => ['ver'],
            'activos_fijos' => ['ver', 'reportes'],
            'nominas' => ['ver', 'reportes'],
            'cumplimiento' => ['ver', 'exportar', 'rts', 'estado_patrimonial'],
            'auditoria' => ['ver', 'exportar'],
            'reportes' => ['generar', 'exportar'],
        ];
        if (in_array($accion, $auditor[$modulo] ?? [], true)) {
            $roles['cumplimiento_auditor'] = 1;
        }

        return $roles;
    }

    public static function obtener(string $key): ?array
    {
        $canonical = self::normalizarClave($key);
        return self::catalogo()[$canonical] ?? null;
    }

    public static function existe(string $key): bool
    {
        return self::obtener($key) !== null;
    }

    public static function esNivelValido(string $key, int $nivel): bool
    {
        $def = self::obtener($key);
        if (!$def) {
            return false;
        }
        return in_array($nivel, $def['niveles_validos'], true);
    }

    public static function porModulo(): array
    {
        $agrupado = [];
        foreach (self::catalogo() as $def) {
            $agrupado[$def['modulo_key']][] = $def;
        }
        return $agrupado;
    }

    public static function especiales(): array
    {
        return array_values(array_filter(
            self::catalogo(),
            fn (array $def) => $def['tipo'] === 'especial'
        ));
    }

    private static function etiquetaLegible(string $modulo, string $accion): string
    {
        return ucfirst(str_replace(['_', '.'], ' ', $accion));
    }

    private static function descripcionLegible(string $modulo, string $accion): string
    {
        $acc = ucfirst(str_replace(['_', '.'], ' ', $accion));
        $mod = ucfirst(str_replace('_', ' ', $modulo));
        return "{$acc} en {$mod}";
    }
}
