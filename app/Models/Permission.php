<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Permission extends Model
{
    use HasFactory;

    protected $fillable = [
        'modulo',
        'accion',
        'descripcion',
    ];

    /**
     * Los usuarios que tienen este permiso
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_permissions');
    }

    /**
     * Crea en BD cualquier par (módulo, acción) definido en $permisosPorModulo que aún no exista.
     * syncPermissions() solo enlaza IDs existentes; sin esto, permisos nuevos se ignoraban en silencio.
     */
    public static function ensureDefinitionsInDatabase(): void
    {
        foreach (self::$permisosPorModulo as $modulo => $acciones) {
            foreach ($acciones as $accion) {
                $descripcion = match ("{$modulo}.{$accion}") {
                    'creditos.editar_tasa_interes' => 'Permite modificar la tasa de interés % al configurar créditos prendarios',
                    'creditos.editar_mora' => 'Permite modificar tasa de mora, tipo y monto fijo al configurar créditos prendarios',
                    'creditos.anular_movimiento' => 'Permite anular pagos y movimientos de créditos prendarios con reversión automática',
                    'caja.anular_movimiento' => 'Permite anular movimientos manuales y transacciones de caja',
                    'caja.editar_fecha_apertura' => 'Permite seleccionar una fecha personalizada al aperturar caja',
                    'boveda.anular_movimiento' => 'Permite anular movimientos y transferencias de bóveda',
                    'boveda.forzar_eliminar' => 'Permite forzar la eliminación de bóvedas con saldo o movimientos recientes bajo confirmación explícita (acción destructiva)',
                    'simulador.editar_tasa_interes' => 'Permite modificar la tasa de interés % en el simulador',
                    'cumplimiento.ver' => 'Ver reportes analíticos de cumplimiento regulatorio e IVE',
                    'cumplimiento.exportar' => 'Exportar reportes de cumplimiento regulatorio e IVE en Excel/CSV',
                    'bancos.reimprimir_cheque' => 'Permite reimprimir cheques ya emitidos o impresos',
                    'bancos.cheques.reimprimir' => 'Alias de bancos.reimprimir_cheque para reimprimir cheques ya emitidos',
                    'bancos.asignar_usuarios_agencia' => 'Permite asignar cheques a usuarios activos de su misma agencia',
                    'bancos.asignar_usuarios_general' => 'Permite asignar cheques a cualquier agencia o usuario activo',
                    'bancos.asignar_transferencias_agencia' => 'Permite asignar depósitos y transferencias a usuarios de su misma agencia',
                    'bancos.asignar_transferencias_general' => 'Permite asignar depósitos y transferencias a cualquier agencia o usuario activo',
                    'bancos.saldos_iniciales' => 'Gestionar saldos iniciales mensuales por cuenta bancaria',
                    'bancos.catalogo_cheques' => 'Gestionar catálogo de campos adicionales dinámicos para cheques',
                    'bancos.reportes' => 'Generar y exportar reportes bancarios (Libro Bancos, Saldos, Conciliación)',
                    'seguridad.ver' => 'Ver módulo consolidado de Seguridad y Permisos (roles, excepciones, niveles y acceso a datos)',
                    'seguridad.gestionar_roles' => 'Crear, editar, restaurar y eliminar roles y plantillas de permisos',
                    'seguridad.gestionar_usuarios' => 'Cambiar rol y configurar excepciones/overrides de permisos por usuario',
                    'seguridad.gestionar_datos' => 'Configurar reglas de acceso a datos (categorías, planes, sucursales, bancos y asesores)',
                    'seguridad.gestionar_modulos' => 'Activar o desactivar módulos del sistema en la instancia',
                    default => ucfirst(str_replace('_', ' ', (string) $accion)).' en '.ucfirst(str_replace('_', ' ', (string) $modulo)),
                };

                self::firstOrCreate(
                    ['modulo' => $modulo, 'accion' => $accion],
                    ['descripcion' => $descripcion]
                );
            }
        }
    }

    /**
     * Permisos por módulo con sus acciones
     */
    public static array $permisosPorModulo = [
        'dashboard' => ['ver'],
        'clientes' => ['ver', 'crear', 'editar', 'eliminar'],
        'sucursales' => ['ver', 'crear', 'editar', 'eliminar'],
        'simulador' => ['usar', 'imprimir', 'guardar', 'editar_tasa_interes'],
        'creditos' => ['ver', 'crear', 'renovar', 'cancelar', 'anular_movimiento', 'pasar_venta', 'editar_tasa_interes', 'editar_mora'],
        'refrendos' => ['ver', 'validar', 'calcular', 'procesar'],
        'prendas' => ['ver', 'editar', 'cambiar_estado', 'vender'],
        'ventas' => ['ver', 'tasar', 'vender', 'apartar', 'crear_plan_pago', 'modificar_precio', 'aplicar_descuento'],
        'caja' => ['abrir', 'cerrar', 'ver_movimientos', 'gestionar_cajas', 'anular_movimiento', 'editar_fecha_apertura'],
        'reportes' => ['generar', 'exportar'],
        'usuarios' => ['ver', 'crear', 'editar', 'eliminar', 'asignar_permisos'],
        'seguridad' => ['ver', 'gestionar_roles', 'gestionar_usuarios', 'gestionar_datos', 'gestionar_modulos'],
        'compras' => ['ver', 'crear', 'editar', 'eliminar'],
        'categorias_productos' => ['ver', 'crear', 'editar', 'eliminar', 'toggle_activa'],
        'gastos' => ['ver', 'crear', 'editar', 'eliminar', 'asignar_credito'],
        'auditoria' => ['ver', 'exportar'], // Solo para superadmin
        'boveda' => ['ver', 'crear', 'editar', 'eliminar', 'forzar_eliminar', 'movimientos', 'aprobar', 'anular_movimiento', 'reportes'],
        'migracion' => ['ver', 'importar', 'descargar_plantilla'],
        'contabilidad' => ['ver', 'configurar', 'asientos', 'reportes', 'crear_partida', 'editar_partida', 'eliminar_partida', 'cerrar_mes', 'reabrir_mes', 'fuentes_fondos', 'plantillas'],
        'bancos' => [
            'ver',
            'gestionar_cuentas',
            'emitir_cheque',
            'anular_cheque',
            'reimprimir_cheque',
            'cheques.reimprimir',
            'asignar_usuarios_agencia',
            'asignar_usuarios_general',
            'asignar_transferencias_agencia',
            'asignar_transferencias_general',
            'saldos_iniciales',
            'catalogo_cheques',
            'movimientos',
            'compensacion',
            'conciliar',
            'reportes',
        ],
        'proveedores' => ['ver', 'crear', 'editar', 'eliminar'],
        'compras_operativas' => ['ver', 'crear', 'anular', 'cxp_abonar'],
        'activos_fijos' => ['ver', 'crear', 'editar', 'movimientos', 'depreciar', 'baja', 'reportes'],
        'nominas' => ['ver', 'empleados', 'procesar', 'cerrar_periodo', 'reabrir_periodo', 'configurar', 'reportes'],
        'metas' => ['ver', 'crear', 'editar'],
        'tickets' => ['ver', 'crear', 'responder', 'cerrar'],
        'cumplimiento' => ['ver', 'exportar', 'rts', 'estado_patrimonial'],
        'cobros' => ['realizar', 'ver', 'imprimir_recibo'],
        'recibos' => ['ver', 'crear', 'imprimir', 'anular'],
        'historial' => ['ver'],
        'otros_gastos' => ['ver', 'crear', 'editar', 'eliminar', 'anular'],
        'cotizaciones' => ['ver', 'crear', 'editar', 'eliminar', 'convertir'],
        'planes_interes' => ['ver', 'crear', 'editar', 'eliminar'],
        'transferencias' => ['ver', 'crear', 'aprobar', 'anular'],
    ];

    /**
     * Permisos especiales opt-in: NO se conceden automáticamente a superadmin/administrador;
     * siempre requieren asignación explícita en user_permissions.
     */
    public static array $permisosOptIn = [
        'caja' => ['editar_fecha_apertura'],
    ];

    /**
     * Permisos por rol por defecto
     */
    public static array $permisosPorRol = [
        'superadmin' => '*', // Todos los permisos, acceso a auditoría y cambio de sucursales
        'administrador' => '*', // Todos los permisos excepto auditoría
        'contador' => [
            'dashboard' => ['ver'],
            'contabilidad' => ['ver', 'configurar', 'asientos', 'reportes', 'crear_partida', 'editar_partida', 'eliminar_partida', 'cerrar_mes', 'reabrir_mes', 'fuentes_fondos', 'plantillas'],
            'bancos' => [
            'ver',
            'gestionar_cuentas',
            'emitir_cheque',
            'anular_cheque',
            'reimprimir_cheque',
            'cheques.reimprimir',
            'asignar_usuarios_agencia',
            'asignar_usuarios_general',
            'asignar_transferencias_agencia',
            'asignar_transferencias_general',
            'saldos_iniciales',
            'catalogo_cheques',
            'movimientos',
            'compensacion',
            'conciliar',
            'reportes',
        ],
            'proveedores' => ['ver', 'crear', 'editar'],
            'compras_operativas' => ['ver', 'crear', 'anular', 'cxp_abonar'],
            'activos_fijos' => ['ver', 'crear', 'editar', 'movimientos', 'depreciar', 'baja', 'reportes'],
            'nominas' => ['ver', 'empleados', 'procesar', 'cerrar_periodo', 'configurar', 'reportes'],
            'cumplimiento' => ['ver', 'exportar', 'rts', 'estado_patrimonial'],
            'reportes' => ['generar', 'exportar'],
            'creditos' => ['ver'],
            'ventas' => ['ver'],
            'compras' => ['ver'],
            'caja' => ['ver_movimientos'],
            'boveda' => ['ver', 'reportes'],
            'gastos' => ['ver'],
            'otros_gastos' => ['ver'],
            'recibos' => ['ver'],
            'historial' => ['ver'],
        ],
        'cajero' => [
            'dashboard' => ['ver'],
            'clientes' => ['ver', 'crear'],
            'creditos' => ['ver', 'crear'],
            'refrendos' => ['ver', 'validar', 'calcular', 'procesar'],
            'compras' => ['ver', 'crear'],
            'caja' => ['abrir', 'cerrar', 'ver_movimientos'],
            'prendas' => ['ver'],
            'gastos' => ['ver', 'asignar_credito'],
            'cobros' => ['realizar', 'ver', 'imprimir_recibo'],
            'recibos' => ['ver', 'crear', 'imprimir'],
            'historial' => ['ver'],
            'otros_gastos' => ['ver', 'crear'],
            'planes_interes' => ['ver'],
        ],
        'tasador' => [
            'dashboard' => ['ver'],
            'clientes' => ['ver'],
            'simulador' => ['usar', 'imprimir', 'guardar'],
            'prendas' => ['ver'],
            'ventas' => ['ver', 'tasar'],
            'compras' => ['ver', 'crear'],
            'planes_interes' => ['ver'],
        ],
        'vendedor' => [
            'dashboard' => ['ver'],
            'clientes' => ['ver', 'crear'],
            'ventas' => ['ver', 'vender', 'apartar', 'crear_plan_pago', 'aplicar_descuento'],
            'compras' => ['ver'],
            'prendas' => ['ver'],
            'cotizaciones' => ['ver', 'crear', 'editar'],
            'caja' => ['abrir', 'cerrar', 'ver_movimientos'],
            'cobros' => ['realizar', 'ver', 'imprimir_recibo'],
            'recibos' => ['ver', 'crear', 'imprimir'],
            'historial' => ['ver'],
        ],
        'supervisor' => [
            'dashboard' => ['ver'],
            'clientes' => ['ver'],
            'refrendos' => ['ver', 'validar', 'calcular', 'procesar'],
            'creditos' => ['ver', 'renovar', 'anular_movimiento'],
            'compras' => ['ver', 'crear', 'editar'],
            'prendas' => ['ver', 'cambiar_estado'],
            'ventas' => ['ver', 'modificar_precio', 'aplicar_descuento'],
            'reportes' => ['generar', 'exportar'],
            'caja' => ['ver_movimientos', 'anular_movimiento'],
            'boveda' => ['ver', 'anular_movimiento'],
            'categorias_productos' => ['ver', 'crear', 'editar'],
            'gastos' => ['ver', 'crear', 'editar', 'asignar_credito'],
            'cobros' => ['realizar', 'ver', 'imprimir_recibo'],
            'recibos' => ['ver', 'crear', 'imprimir', 'anular'],
            'historial' => ['ver'],
            'otros_gastos' => ['ver', 'crear', 'anular'],
            'cotizaciones' => ['ver', 'crear', 'editar', 'eliminar', 'convertir'],
            'planes_interes' => ['ver'],
            'transferencias' => ['ver'],
        ],
    ];
}
