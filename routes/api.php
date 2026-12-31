<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\SucursalController;
use App\Http\Controllers\GeoNamesController;
use App\Http\Controllers\CategoriaProductoController;
use App\Http\Controllers\PlanInteresCategoriaController;
use App\Http\Controllers\MotorCreditosController;
use App\Http\Controllers\PwaInvitacionController;
use App\Http\Controllers\ControlSistemaController;
use App\Http\Controllers\CreditoPrendarioController;
use App\Http\Controllers\BovedaController;
use App\Http\Controllers\PrendaController;
use App\Http\Controllers\CajaController;
use App\Http\Controllers\DenominacionController;
use App\Http\Controllers\ReciboController;
use App\Http\Controllers\ReporteCajaController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\CompraController;
use App\Http\Controllers\OtrosGastosController;
use App\Http\Controllers\ClienteBorradorController;
use App\Http\Controllers\Api\ReporteComprasController;
use App\Http\Controllers\ReporteCreditosController;
use App\Http\Controllers\ReporteVentasController;
use App\Http\Controllers\AuditoriaController;
use App\Http\Controllers\ContabilidadController;
use App\Http\Controllers\ParametrizacionCuentasController;
use App\Http\Controllers\NomenclaturaController;
use App\Http\Controllers\DiarioContableController;
use App\Http\Controllers\ConfiguracionSistemaController;
use App\Http\Controllers\DocumentoConfiguracionController;
use App\Http\Controllers\CumplimientoController;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/
    /*Rutas de salud API */
    Route::get('/ping', function () {
        return response()->json([
            'status' => 'success',
            'message' => 'Pong'
        ]);
    });
    Route::get('/version', function () {
        return response()->json([
            'status' => 'success',
            'version' => '1.0.0'
        ]);
    });
        Route::get('/ping', function () {
        return response()->json([
            'status' => 'success',
            'message' => 'Pong'
        ]);
    });

    Route::get('/version', function () {
        return response()->json([
            'status' => 'success',
            'version' => '1.0.0'
        ]);
    });

    Route::get('/health', function () {
        return response()->json([
            'status' => 'success',
            'message' => 'API is healthy'
        ]);
    });

    Route::get('/BD', function () {
        try {
            DB::connection()->getPdo();
            return response()->json([
                'status' => 'success',
                'message' => 'Base de datos conectada'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Base de datos no conectada'
            ]);
        }
    })->middleware(['auth:sanctum', 'superadmin']);

Route::prefix('v1')->group(function () {
    // 🔒 Rutas públicas de autenticación y portal de instalación PWA con rate limiting
    Route::middleware('throttle:60,1')->group(function () {
        Route::post('/auth/login', [AuthController::class, 'login']);
        Route::get('/pwa/politica', [PwaInvitacionController::class, 'politica']);
        Route::get('/pwa/invitaciones/{token}/validar', [PwaInvitacionController::class, 'validar']);
        Route::post('/pwa/invitaciones/{token}/consumir', [PwaInvitacionController::class, 'consumir']);
        Route::get('/sistema/estado-publico', [ControlSistemaController::class, 'estadoPublico']);
    });


    // Rutas protegidas (incluye candado de usuarios temporales y suspensión por falta de pago)
    Route::middleware(['auth:sanctum', 'acceso.sistema'])->group(function () {
        // Dashboard
        Route::middleware('permiso:dashboard')->group(function () {
            Route::get('/dashboard', [DashboardController::class, 'index']);
            Route::get('/dashboard/graficas', [DashboardController::class, 'graficas']);
            Route::get('/dashboard/alertas', [DashboardController::class, 'alertas']);
        });
        Route::get('/modulos-activos', [\App\Http\Controllers\SistemaModuloController::class, 'activos']);

        // Autenticación (sin scope de sucursal)
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::get('/auth/permisos-efectivos', [\App\Http\Controllers\Security\SeguridadPermisosController::class, 'misPermisosEfectivos']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/auth/logout-all', [AuthController::class, 'logoutAll']);
        Route::post('/auth/change-password', [AuthController::class, 'changePassword']);
        Route::post('/auth/refresh-token', [AuthController::class, 'refreshToken']);
        Route::post('/auth/cambiar-sucursal', [AuthController::class, 'cambiarSucursal']);

        // Notificaciones en tiempo real (sin scope de sucursal)
        Route::get('/notificaciones', [\App\Http\Controllers\Operativos\OperativosController::class, 'listarNotificaciones']);
        Route::post('/notificaciones/leer-todas', [\App\Http\Controllers\Operativos\OperativosController::class, 'marcarTodasNotificacionesLeidas']);
        Route::post('/notificaciones/eliminar-todas', [\App\Http\Controllers\Operativos\OperativosController::class, 'eliminarNotificacionesBandeja']);
        Route::post('/notificaciones/{id}/leer', [\App\Http\Controllers\Operativos\OperativosController::class, 'marcarNotificacionLeida']);
        Route::post('/notificaciones/{id}/eliminar', [\App\Http\Controllers\Operativos\OperativosController::class, 'eliminarNotificacion']);
        // Biometría desactivada temporalmente (sin lector USB en producción)
        // Route::get('/biometria/estado', [\App\Http\Controllers\Operativos\OperativosController::class, 'estadoBiometria']);
        // Route::post('/biometria/configurar', [\App\Http\Controllers\Operativos\OperativosController::class, 'configurarBiometria']);

        // Enlaces protegidos de instalación PWA (delegable vía seguridad.gestionar_modulos)
        Route::middleware('permiso:seguridad,gestionar_modulos')->prefix('seguridad')->group(function () {
            Route::get('/pwa-invitaciones', [PwaInvitacionController::class, 'index']);
            Route::post('/pwa-invitaciones', [PwaInvitacionController::class, 'store']);
            Route::post('/pwa-invitaciones/{id}/revocar', [PwaInvitacionController::class, 'revocar']);
            Route::put('/pwa-politica', [PwaInvitacionController::class, 'actualizarPolitica']);
            Route::post('/pwa-politica', [PwaInvitacionController::class, 'actualizarPolitica']);
        });

        // Control de Sistema (Suspensión por falta de pago + Usuarios Temporales/Demo — EXCLUSIVO SUPERADMIN)
        Route::middleware('superadmin')->prefix('seguridad')->group(function () {
            Route::get('/control-sistema', [ControlSistemaController::class, 'index']);
            Route::put('/control-sistema/suspension', [ControlSistemaController::class, 'actualizarSuspension']);
            Route::post('/control-sistema/suspension', [ControlSistemaController::class, 'actualizarSuspension']);
            Route::post('/usuarios-temporales', [ControlSistemaController::class, 'crearUsuarioTemporal']);
            Route::post('/usuarios-temporales/{id}/extender', [ControlSistemaController::class, 'extenderUsuarioTemporal']);
            Route::post('/usuarios-temporales/{id}/desactivar', [ControlSistemaController::class, 'desactivarUsuarioTemporal']);
        });

        // Auditoría (solo superadmin - sin scope de sucursal; modulos-sistema delegable vía seguridad.gestionar_modulos)
        Route::prefix('auditoria')->group(function () {
            Route::get('/modulos-sistema', [\App\Http\Controllers\SistemaModuloController::class, 'index'])->middleware('permiso:seguridad,gestionar_modulos');
            Route::put('/modulos-sistema/{moduloKey}', [\App\Http\Controllers\SistemaModuloController::class, 'actualizar'])->middleware('permiso:seguridad,gestionar_modulos');
            Route::post('/modulos-sistema/{moduloKey}', [\App\Http\Controllers\SistemaModuloController::class, 'actualizar'])->middleware('permiso:seguridad,gestionar_modulos');
            Route::middleware('superadmin')->group(function () {
                Route::get('/', [AuditoriaController::class, 'index']);
                Route::get('/estadisticas', [AuditoriaController::class, 'estadisticas']);
                Route::get('/modulos', [AuditoriaController::class, 'modulos']);
                Route::get('/acciones', [AuditoriaController::class, 'acciones']);
                Route::post('/test', [AuditoriaController::class, 'test']);
                Route::get('/logs', [\App\Http\Controllers\LogController::class, '__invoke']);
                Route::get('/{id}', [AuditoriaController::class, 'show'])->whereNumber('id');
            });
        });

        // Errores de Sistema (solo superadmin)
        Route::prefix('system-errors')->middleware('superadmin')->group(function () {
            Route::get('/', [\App\Http\Controllers\SystemErrorController::class, 'index']);
            Route::get('/{id}', [\App\Http\Controllers\SystemErrorController::class, 'show']);
            Route::post('/clear', [\App\Http\Controllers\SystemErrorController::class, 'clear']);
        });

        // ⚙️ Configuraciones del Sistema (parámetros globales desde BD)
        Route::prefix('configuraciones-sistema')->group(function () {
            Route::get('/', [ConfiguracionSistemaController::class, 'index']);
            Route::get('/cash-vault-integration', [ConfiguracionSistemaController::class, 'cashVaultIntegration']);
            Route::post('/cash-vault-integration/toggle', [ConfiguracionSistemaController::class, 'toggleCashVaultIntegration']);
            Route::get('/{clave}', [ConfiguracionSistemaController::class, 'show']);
            Route::put('/', [ConfiguracionSistemaController::class, 'update']);
        });

        // Sucursales (sin scope - /activas libre para selectores autenticados)
        Route::get('/sucursales/activas', [SucursalController::class, 'activas']);
        Route::middleware('permiso:sucursales')->group(function () {
            Route::get('/sucursales', [SucursalController::class, 'index']);
            Route::get('/sucursales/{id}', [SucursalController::class, 'show']);
            Route::post('/sucursales', [SucursalController::class, 'store']);
            Route::put('/sucursales/{id}', [SucursalController::class, 'update']);
            Route::delete('/sucursales/{id}', [SucursalController::class, 'destroy']);
            Route::post('/sucursales/{id}/toggle-activa', [SucursalController::class, 'toggleActiva']);
        });

        // Permisos (sin scope de sucursal — legacy compatible)
        Route::middleware('permiso:usuarios,asignar_permisos')->group(function () {
            Route::get('/permisos', [PermissionController::class, 'index']);
            Route::get('/permisos/rol/{rol}', [PermissionController::class, 'getRolePermissions']);
            Route::get('/usuarios/{id}/permisos', [PermissionController::class, 'getUserPermissions']);
            Route::put('/usuarios/{id}/permisos', [PermissionController::class, 'updateUserPermissions']);
            Route::post('/usuarios/{id}/permisos/reset', [PermissionController::class, 'resetToDefault']);
        });

        // Seguridad Integral Consolidada (por defecto solo superadmin; delegable vía permisos seguridad.*)
        Route::prefix('seguridad')->group(function () {
            Route::get('/catalogo', [\App\Http\Controllers\Security\SeguridadPermisosController::class, 'catalogo'])->middleware('permiso:seguridad,ver');
            Route::get('/roles', [\App\Http\Controllers\Security\SeguridadPermisosController::class, 'listarRoles'])->middleware('permiso:seguridad,ver');
            Route::post('/roles', [\App\Http\Controllers\Security\SeguridadPermisosController::class, 'crearRol'])->middleware('permiso:seguridad,gestionar_roles');
            Route::put('/roles/{id}', [\App\Http\Controllers\Security\SeguridadPermisosController::class, 'actualizarRol'])->middleware('permiso:seguridad,gestionar_roles');
            Route::post('/roles/{id}/restaurar-plantilla', [\App\Http\Controllers\Security\SeguridadPermisosController::class, 'restaurarPlantillaRol'])->middleware('permiso:seguridad,gestionar_roles');
            Route::delete('/roles/{id}', [\App\Http\Controllers\Security\SeguridadPermisosController::class, 'eliminarRol'])->middleware('permiso:seguridad,gestionar_roles');

            Route::get('/usuarios', [\App\Http\Controllers\Security\SeguridadPermisosController::class, 'listarUsuariosSeguridad'])->middleware('permiso:seguridad,ver');
            Route::get('/usuarios/{id}/permisos-efectivos', [\App\Http\Controllers\Security\SeguridadPermisosController::class, 'permisosEfectivosUsuario'])->middleware('permiso:seguridad,ver');
            Route::put('/usuarios/{id}/rol', [\App\Http\Controllers\Security\SeguridadPermisosController::class, 'asignarRolUsuario'])->middleware('permiso:seguridad,gestionar_usuarios');
            Route::put('/usuarios/{id}/overrides', [\App\Http\Controllers\Security\SeguridadPermisosController::class, 'guardarOverridesUsuario'])->middleware('permiso:seguridad,gestionar_usuarios');

            Route::get('/datos/recursos', [\App\Http\Controllers\Security\SeguridadPermisosController::class, 'recursosDatos'])->middleware('permiso:seguridad,ver');
            Route::get('/usuarios/{id}/datos', [\App\Http\Controllers\Security\SeguridadPermisosController::class, 'obtenerDatosUsuario'])->middleware('permiso:seguridad,ver');
            Route::put('/usuarios/{id}/datos', [\App\Http\Controllers\Security\SeguridadPermisosController::class, 'guardarDatosUsuario'])->middleware('permiso:seguridad,gestionar_datos');
        });

        // 🏢 RUTAS CON SCOPE DE SUCURSAL (todas las operaciones CRUD normales)
        Route::middleware('sucursal.scope')->group(function () {
            // Usuarios
            Route::middleware('permiso:usuarios')->group(function () {
                Route::get('/usuarios', [UserController::class, 'index']);
                Route::get('/usuarios/{id}', [UserController::class, 'show']);
                Route::post('/usuarios', [UserController::class, 'store']);
                Route::put('/usuarios/{id}', [UserController::class, 'update']);
                Route::delete('/usuarios/{id}', [UserController::class, 'destroy']);
                Route::post('/usuarios/{id}/toggle-activo', [UserController::class, 'toggleActivo']);
                Route::post('/usuarios/{id}/cambiar-password', [UserController::class, 'changePassword']);
                Route::post('/usuarios/{id}/foto', [UserController::class, 'uploadPhoto']); // Nueva ruta para foto de perfil
            });

            // Clientes
            Route::middleware('permiso:clientes')->group(function () {
                Route::get('/clientes/activos', [ClienteController::class, 'activos']);
                Route::get('/clientes/consulta-nit/{nit}', [ClienteController::class, 'consultaNit']);
                Route::get('/clientes/consulta-cui/{cui}', [ClienteController::class, 'consultaCui']);
                Route::get('/clientes/reporte', [ClienteController::class, 'reporte']);
                Route::get('/clientes/reportes/{tipo}/{formato?}', [\App\Http\Controllers\ReporteClientesController::class, 'generar'])
                    ->where('tipo', 'directorio|cartera|mora|vip_ranking|kyc_ive|altas_inactivos')
                    ->where('formato', 'json|pdf|excel');
                Route::post('/clientes/toggle-masivo', [ClienteController::class, 'toggleMasivo']);
                Route::get('/clientes/borradores', [ClienteBorradorController::class, 'index']);
                Route::post('/clientes/borradores', [ClienteBorradorController::class, 'store']);
                Route::put('/clientes/borradores/{id}', [ClienteBorradorController::class, 'update']);
                Route::delete('/clientes/borradores/{id}', [ClienteBorradorController::class, 'destroy']);
                Route::get('/clientes', [ClienteController::class, 'index']);
                Route::get('/clientes/{id}', [ClienteController::class, 'show']);
                Route::get('/clientes/{id}/ficha', [ClienteController::class, 'ficha']);
                Route::post('/clientes/{id}/ficha/pdf', [ClienteController::class, 'descargarFichaCliente']);
                Route::post('/clientes/{id}/feic/pdf', [ClienteController::class, 'descargarFeicCliente']);
                Route::get('/clientes/{id}/creditos-prendarios', [ClienteController::class, 'creditosPrendarios']);
                Route::post('/clientes', [ClienteController::class, 'store']);
                Route::put('/clientes/{id}', [ClienteController::class, 'update']);
                Route::delete('/clientes/{id}', [ClienteController::class, 'destroy']);
                Route::post('/clientes/{id}/foto', [ClienteController::class, 'uploadPhoto']);
            });

            // Categorías de Productos
            Route::middleware('permiso:categorias_productos')->group(function () {
                Route::get('/categorias-productos', [CategoriaProductoController::class, 'index']);
                Route::get('/categorias-productos/activas', [CategoriaProductoController::class, 'getActivas']);
                Route::get('/categorias-productos/{id}', [CategoriaProductoController::class, 'show']);
                Route::post('/categorias-productos', [CategoriaProductoController::class, 'store']);
                Route::put('/categorias-productos/{id}', [CategoriaProductoController::class, 'update']);
                Route::delete('/categorias-productos/{id}', [CategoriaProductoController::class, 'destroy']);
                Route::post('/categorias-productos/{id}/toggle-activa', [CategoriaProductoController::class, 'toggleActiva']);
            });

            // Planes de Interés por Categoría
            Route::middleware('permiso:planes_interes')->group(function () {
                Route::get('/planes-interes', [PlanInteresCategoriaController::class, 'index']);
                Route::get('/planes-interes/{id}', [PlanInteresCategoriaController::class, 'show']);
                Route::get('/categorias-productos/{categoria_id}/planes-interes', [PlanInteresCategoriaController::class, 'getPorCategoria']);
                Route::post('/planes-interes', [PlanInteresCategoriaController::class, 'store']);
                Route::put('/planes-interes/{id}', [PlanInteresCategoriaController::class, 'update']);
                Route::delete('/planes-interes/{id}', [PlanInteresCategoriaController::class, 'destroy']);
                Route::post('/planes-interes/{id}/toggle-activo', [PlanInteresCategoriaController::class, 'toggleActivo']);
                Route::post('/planes-interes/{id}/set-default', [PlanInteresCategoriaController::class, 'setDefault']);
                Route::post('/planes-interes/{id}/calcular-proyeccion', [PlanInteresCategoriaController::class, 'calcularProyeccion']);

                // Motor Universal de Créditos: Calendario Laboral y Feriados
                Route::get('/motor-creditos/calendario', [MotorCreditosController::class, 'calendario']);
                Route::put('/motor-creditos/calendario-laboral', [MotorCreditosController::class, 'guardarCalendarioLaboral']);
                Route::post('/motor-creditos/feriados', [MotorCreditosController::class, 'crearFeriado']);
                Route::delete('/motor-creditos/feriados/{id}', [MotorCreditosController::class, 'eliminarFeriado']);
            });

            // Simulador a fecha futura (Motor Universal)
            Route::post('/motor-creditos/simular-fecha-corte', [MotorCreditosController::class, 'simularFechaCorte'])
                ->middleware('permiso:creditos,ver');

            // GeoNames (Guatemala) - sin scope porque son datos públicos de referencia
        });

        // GeoNames (sin scope - datos de referencia)
        Route::get('/geonames/departamentos', [GeoNamesController::class, 'obtenerDepartamentos']);
        Route::get('/geonames/municipios/{geonameId}', [GeoNamesController::class, 'obtenerMunicipios']);
        Route::get('/geonames/guatemala-completo', [GeoNamesController::class, 'obtenerGuatemalaCompleto']);

        // CONTINUACIÓN DE RUTAS CON SCOPE
        Route::middleware('sucursal.scope')->group(function () {
            // Códigos Pre-reservados (para wizard de créditos)
            Route::get('/codigos-prereservados/token', [\App\Http\Controllers\CodigoPrereservadoController::class, 'generarToken']);
            Route::post('/codigos-prereservados/reservar', [\App\Http\Controllers\CodigoPrereservadoController::class, 'reservar']);
            Route::get('/codigos-prereservados/obtener', [\App\Http\Controllers\CodigoPrereservadoController::class, 'obtener']);
            Route::post('/codigos-prereservados/liberar', [\App\Http\Controllers\CodigoPrereservadoController::class, 'liberar']);

            // Bóvedas y Movimientos de bóveda
            Route::middleware('permiso:boveda')->group(function () {
                Route::get('/bovedas/consolidacion', [BovedaController::class, 'consolidacion']); // Antes de {id}
                Route::get('/bovedas/exportar', [BovedaController::class, 'exportarBovedas']);
                Route::get('/bovedas/consolidacion/exportar', [BovedaController::class, 'exportarConsolidacion']);
                Route::get('/bovedas/consolidacion/pdf', [BovedaController::class, 'exportarConsolidacionPDF']);
                Route::get('/bovedas', [BovedaController::class, 'index']);
                Route::post('/bovedas', [BovedaController::class, 'store']);
                Route::get('/bovedas/{id}', [BovedaController::class, 'show']);
                Route::put('/bovedas/{id}', [BovedaController::class, 'update']);
                Route::delete('/bovedas/{id}', [BovedaController::class, 'destroy']);
                Route::post('/bovedas/{id}/movimientos', [BovedaController::class, 'registrarMovimiento'])->middleware('periodo.abierto');
                Route::get('/bovedas/{id}/historial', [BovedaController::class, 'historialMovimientos']);
                Route::get('/bovedas/{id}/exportar-movimientos', [BovedaController::class, 'exportarMovimientos']);
                Route::get('/bovedas/{id}/exportar-movimientos-pdf', [BovedaController::class, 'exportarMovimientosPDF']);

                // Movimientos de bóveda
                Route::get('/bovedas-movimientos/pendientes', [BovedaController::class, 'movimientosPendientes']);
                Route::post('/bovedas-movimientos/{id}/aprobar', [BovedaController::class, 'aprobarMovimiento'])->middleware('periodo.abierto');
                Route::post('/bovedas-movimientos/{id}/rechazar', [BovedaController::class, 'rechazarMovimiento']);
                Route::post('/bovedas-movimientos/{id}/anular', [BovedaController::class, 'anularMovimiento'])->middleware('periodo.abierto');
                Route::put('/bovedas-movimientos/{id}', [BovedaController::class, 'actualizarMovimiento'])->middleware('periodo.abierto');
            });

            // Recibos
            Route::middleware('permiso:recibos')->group(function () {
                // Recibos - rutas sin parámetro ID primero
                Route::get('/recibos', [ReciboController::class, 'index']);
                Route::get('/recibos/pagos', [ReciboController::class, 'recibosPagos']);
                Route::post('/recibos', [ReciboController::class, 'store'])->middleware('periodo.abierto');
                Route::get('/recibos/siguiente-numero', [ReciboController::class, 'siguienteNumero']);
                Route::get('/recibos/reporte', [ReciboController::class, 'reporte']);
                Route::get('/recibos/buscar-cliente', [ReciboController::class, 'buscarCliente']);
                // Recibos - rutas con parámetro ID después
                Route::get('/recibos/{id}', [ReciboController::class, 'show']);
                Route::post('/recibos/{id}/anular', [ReciboController::class, 'anular'])->middleware('periodo.abierto');
                Route::get('/recibos/{id}/pdf', [ReciboController::class, 'generarPDF']);
            });

            // Créditos Prendarios
            Route::middleware('permiso:creditos')->group(function () {
                Route::get('/creditos-prendarios', [CreditoPrendarioController::class, 'index']);
                Route::get('/creditos-prendarios/estadisticas', [CreditoPrendarioController::class, 'getEstadisticas']);
                Route::get('/creditos-prendarios/{id}', [CreditoPrendarioController::class, 'show']);
                Route::get('/creditos-prendarios/{id}/plan-pagos', [CreditoPrendarioController::class, 'getPlanPagos']);
                Route::get('/creditos-prendarios/{id}/movimientos', [CreditoPrendarioController::class, 'getMovimientos']);
                Route::get('/creditos-prendarios/{id}/saldo', [CreditoPrendarioController::class, 'getSaldo']);
                Route::post('/creditos-prendarios', [CreditoPrendarioController::class, 'store'])->middleware('periodo.abierto');
                Route::put('/creditos-prendarios/{id}', [CreditoPrendarioController::class, 'update'])->middleware('periodo.abierto');
                Route::patch('/creditos-prendarios/{id}', [CreditoPrendarioController::class, 'update'])->middleware('periodo.abierto');
                Route::post('/creditos-prendarios/{id}/desembolsar', [CreditoPrendarioController::class, 'desembolsar'])->middleware('periodo.abierto');
                Route::get('/creditos-prendarios/{id}/desembolso-medios', [\App\Http\Controllers\Operativos\OperativosController::class, 'listarMediosDesembolso']);
                Route::post('/creditos-prendarios/{id}/reestructurar-plan', [\App\Http\Controllers\Operativos\OperativosController::class, 'reestructurarPlan'])->middleware('periodo.abierto');
                Route::get('/creditos-prendarios/{id}/reestructuraciones', [\App\Http\Controllers\Operativos\OperativosController::class, 'historialReestructuraciones']);
                Route::post('/creditos/{id}/reestructurar-plan', [\App\Http\Controllers\Operativos\OperativosController::class, 'reestructurarPlan'])->middleware('periodo.abierto');
                Route::get('/creditos/{id}/reestructuraciones', [\App\Http\Controllers\Operativos\OperativosController::class, 'historialReestructuraciones']);
            });

            // KPIs y Metas Mensuales (Fase 6)
            Route::get('/metas-mensuales/reporte/{formato}', [\App\Http\Controllers\Operativos\OperativosController::class, 'reporteMetas'])->where('formato', 'pdf|excel')->middleware('modulo:metas');
            Route::get('/metas-mensuales/usuarios', [\App\Http\Controllers\Operativos\OperativosController::class, 'listarUsuariosMetas'])->middleware('modulo:metas');
            Route::get('/metas-mensuales', [\App\Http\Controllers\Operativos\OperativosController::class, 'listarMetas'])->middleware('modulo:metas');
            Route::post('/metas-mensuales', [\App\Http\Controllers\Operativos\OperativosController::class, 'guardarMeta'])->middleware('modulo:metas');
            Route::put('/metas-mensuales/{id}', [\App\Http\Controllers\Operativos\OperativosController::class, 'actualizarMeta'])->middleware('modulo:metas');
            Route::delete('/metas-mensuales/{id}', [\App\Http\Controllers\Operativos\OperativosController::class, 'eliminarMeta'])->middleware('modulo:metas');

            // Tickets Internos (Fase 6)
            Route::middleware('permiso:tickets')->group(function () {
                Route::get('/tickets-internos', [\App\Http\Controllers\Operativos\OperativosController::class, 'listarTickets']);
                Route::post('/tickets-internos', [\App\Http\Controllers\Operativos\OperativosController::class, 'crearTicket']);
                Route::get('/tickets-internos/{id}', [\App\Http\Controllers\Operativos\OperativosController::class, 'verTicket']);
                Route::match(['patch', 'put'], '/tickets-internos/{id}/asignar', [\App\Http\Controllers\Operativos\OperativosController::class, 'asignarTicket']);
                Route::match(['patch', 'put'], '/tickets-internos/{id}/estado', [\App\Http\Controllers\Operativos\OperativosController::class, 'cambiarEstadoTicket']);
                Route::post('/tickets-internos/{id}/comentarios', [\App\Http\Controllers\Operativos\OperativosController::class, 'agregarComentarioTicket']);
            });

            // Verificación Biométrica / Huella Digital desactivada temporalmente
            // Route::get('/biometria/clientes/{clienteId}', [\App\Http\Controllers\Operativos\OperativosController::class, 'listarBiometriasCliente']);
            // Route::post('/biometria/enrolar', [\App\Http\Controllers\Operativos\OperativosController::class, 'enrolarBiometria']);
            // Route::post('/biometria/verificar', [\App\Http\Controllers\Operativos\OperativosController::class, 'verificarBiometria']);

            Route::middleware('permiso:creditos')->group(function () {
                Route::post('/creditos-prendarios/{id}/pagar', [CreditoPrendarioController::class, 'pagar'])->middleware('periodo.abierto');
                Route::post('/creditos-prendarios/{id}/aprobar', [CreditoPrendarioController::class, 'aprobar']);
                Route::post('/creditos-prendarios/{id}/rechazar', [CreditoPrendarioController::class, 'rechazar']);
                Route::get('/creditos-prendarios/{id}/transiciones', [CreditoPrendarioController::class, 'getTransiciones']);
                Route::get('/creditos-prendarios/{id}/auditoria', [CreditoPrendarioController::class, 'getAuditoria']);
                Route::get('/creditos-prendarios/{id}/plan-pagos/pdf', [CreditoPrendarioController::class, 'descargarPlanPagos']);
                Route::get('/creditos-prendarios/{id}/contrato/pdf', [CreditoPrendarioController::class, 'descargarContrato']);
                Route::get('/creditos-prendarios/{id}/recibo/pdf', [CreditoPrendarioController::class, 'descargarRecibo']);
                Route::get('/creditos-prendarios/{id}/historial-pagos/pdf', [CreditoPrendarioController::class, 'descargarHistorialPagos']);
                Route::post('/creditos-prendarios/preliminar/recibo', [CreditoPrendarioController::class, 'generarReciboPreliminar']);
                Route::post('/creditos-prendarios/preliminar/contrato', [CreditoPrendarioController::class, 'generarContratoPreliminar']);
                Route::post('/creditos-prendarios/preliminar/plan-pagos', [CreditoPrendarioController::class, 'generarPlanPagosPreliminar']);
                Route::post('/creditos-prendarios/simular-plan', [CreditoPrendarioController::class, 'simularPlan']);
                Route::post('/creditos-prendarios/{id}/movimientos/{movimiento_id}/anular', [CreditoPrendarioController::class, 'anularMovimiento'])->middleware('periodo.abierto');
                Route::delete('/creditos-prendarios/{id}', [CreditoPrendarioController::class, 'destroy'])->middleware('periodo.abierto');

                // ========== REFRENDOS (Sistema de Refrendos Mejorado) ==========
                Route::get('/creditos-prendarios/{credito_id}/refrendos', [\App\Http\Controllers\RefrendoController::class, 'index']);
                Route::post('/creditos-prendarios/{credito_id}/refrendos/validar', [\App\Http\Controllers\RefrendoController::class, 'validar']);
                Route::post('/creditos-prendarios/{credito_id}/refrendos/calcular', [\App\Http\Controllers\RefrendoController::class, 'calcular']);
                Route::post('/creditos-prendarios/{credito_id}/refrendos', [\App\Http\Controllers\RefrendoController::class, 'store'])->middleware('periodo.abierto');
            });

            // ========== TRANSFERENCIAS INTER-SUCURSALES ==========
            Route::middleware('permiso:transferencias')->group(function () {
                Route::get('/transferencias-prendas', [\App\Http\Controllers\TransferenciaPrendaController::class, 'index']);
                Route::get('/transferencias-prendas/estadisticas', [\App\Http\Controllers\TransferenciaPrendaController::class, 'estadisticas']);
                Route::post('/transferencias-prendas', [\App\Http\Controllers\TransferenciaPrendaController::class, 'store']);
                Route::get('/transferencias-prendas/{id}', [\App\Http\Controllers\TransferenciaPrendaController::class, 'show']);
                Route::post('/transferencias-prendas/{id}/autorizar', [\App\Http\Controllers\TransferenciaPrendaController::class, 'autorizar']);
                Route::post('/transferencias-prendas/{id}/enviar', [\App\Http\Controllers\TransferenciaPrendaController::class, 'enviar']);
                Route::post('/transferencias-prendas/{id}/recibir', [\App\Http\Controllers\TransferenciaPrendaController::class, 'recibir']);
                Route::post('/transferencias-prendas/{id}/rechazar', [\App\Http\Controllers\TransferenciaPrendaController::class, 'rechazar']);
            });

            // ========== GASTOS (Módulo de cargos para créditos) ==========
            Route::middleware('permiso:gastos')->group(function () {
                // Catálogo de gastos
                Route::get('/gastos', [\App\Http\Controllers\GastoController::class, 'index']);
                Route::post('/gastos', [\App\Http\Controllers\GastoController::class, 'store']);
                Route::get('/gastos/{id}', [\App\Http\Controllers\GastoController::class, 'show']);
                Route::put('/gastos/{id}', [\App\Http\Controllers\GastoController::class, 'update']);
                Route::delete('/gastos/{id}', [\App\Http\Controllers\GastoController::class, 'destroy']);
                Route::post('/gastos/{id}/restaurar', [\App\Http\Controllers\GastoController::class, 'restore']);
                Route::post('/gastos/{id}/calcular', [\App\Http\Controllers\GastoController::class, 'calcular']);
            });

            // Gastos de crédito (asociación)
            Route::middleware('permiso:creditos')->group(function () {
                Route::get('/creditos-prendarios/{cred_id}/gastos', [\App\Http\Controllers\CreditoGastosController::class, 'index']);
                Route::post('/creditos-prendarios/{cred_id}/gastos', [\App\Http\Controllers\CreditoGastosController::class, 'sync']);
                Route::delete('/creditos-prendarios/{cred_id}/gastos/{gas_id}', [\App\Http\Controllers\CreditoGastosController::class, 'destroy']);
                Route::post('/creditos-prendarios/{cred_id}/gastos/recalcular', [\App\Http\Controllers\CreditoGastosController::class, 'recalcular']);
                Route::post('/creditos/preview-gastos', [\App\Http\Controllers\CreditoGastosController::class, 'preview']);
                // ========== FIN GASTOS ==========

                // Pagos y Ledger
                Route::get('/creditos-prendarios/{id}/calculo-pago', [\App\Http\Controllers\PagoController::class, 'calcularPago']);
                Route::post('/creditos-prendarios/{id}/pagos', [\App\Http\Controllers\PagoController::class, 'ejecutarPago'])->middleware('periodo.abierto');
                Route::get('/creditos-prendarios/{id}/movimientos/{movimientoId}/recibo', [\App\Http\Controllers\PagoController::class, 'generarReciboPago']); // Recibo PDF de pago
                Route::post('/creditos-prendarios/{id}/reactivar', [CreditoPrendarioController::class, 'reactivar']);
            });

            // Prendas
            Route::middleware('permiso:prendas')->group(function () {
                Route::get('/prendas/reporte', [PrendaController::class, 'reporte']);
                Route::get('/prendas', [PrendaController::class, 'index']);
                Route::get('/prendas/estadisticas', [PrendaController::class, 'getEstadisticas']);
                Route::get('/prendas/en-venta', [PrendaController::class, 'getEnVenta']);
                Route::get('/prendas/{id}', [PrendaController::class, 'show']);
                Route::post('/prendas', [PrendaController::class, 'store']);
                Route::put('/prendas/{id}', [PrendaController::class, 'update']);
                Route::patch('/prendas/{id}', [PrendaController::class, 'update']); // Permitir PATCH también
                Route::put('/prendas/{id}/ubicacion', [PrendaController::class, 'actualizarUbicacion']);
                Route::patch('/prendas/{id}/ubicacion', [PrendaController::class, 'actualizarUbicacion']);
                Route::delete('/prendas/{id}', [PrendaController::class, 'destroy']);
                Route::post('/prendas/{id}/foto', [PrendaController::class, 'uploadPhoto']);
                Route::post('/prendas/{id}/recuperar', [PrendaController::class, 'marcarRecuperada']);
                Route::post('/prendas/{id}/poner-venta', [PrendaController::class, 'marcarEnVenta']);
                Route::post('/prendas/{id}/vender', [PrendaController::class, 'marcarVendida']);
                Route::post('/prendas/{id}/reservar-temporal', [PrendaController::class, 'reservarTemporal']); // NUEVO

                // Imágenes de Prendas (CRUD normalizado)
                Route::get('/prendas/{prendaId}/imagenes', [\App\Http\Controllers\PrendaImagenController::class, 'index']);
                Route::post('/prendas/{prendaId}/imagenes', [\App\Http\Controllers\PrendaImagenController::class, 'store']);
                Route::get('/prendas/{prendaId}/imagenes/{imagenId}', [\App\Http\Controllers\PrendaImagenController::class, 'show']);
                Route::put('/prendas/{prendaId}/imagenes/{imagenId}', [\App\Http\Controllers\PrendaImagenController::class, 'update']);
                Route::delete('/prendas/{prendaId}/imagenes/{imagenId}', [\App\Http\Controllers\PrendaImagenController::class, 'destroy']);
                Route::post('/prendas/{prendaId}/imagenes/reordenar', [\App\Http\Controllers\PrendaImagenController::class, 'reordenar']);
                Route::post('/prendas/{prendaId}/imagenes/{imagenId}/principal', [\App\Http\Controllers\PrendaImagenController::class, 'establecerPrincipal']);
            });
            Route::get('/imagenes/duplicados', [\App\Http\Controllers\PrendaImagenController::class, 'buscarDuplicados']);

            // Ventas (rutas específicas ANTES de /ventas/{id} para evitar que "planes-pago" etc. se interpreten como id)
            Route::middleware('permiso:ventas')->group(function () {
                Route::get('/ventas/debug', [\App\Http\Controllers\VentaController::class, 'debug']); // DEBUG TEMPORAL
                Route::get('/ventas/pendientes-pago', [\App\Http\Controllers\VentaController::class, 'ventasPendientesPago']); // Ventas con saldo pendiente
                Route::get('/ventas/apartados', [\App\Http\Controllers\VentaPlanPagoController::class, 'listarApartados']); // Listar apartados
                Route::get('/ventas/planes-pago/resumen', [\App\Http\Controllers\VentaPlanPagoController::class, 'resumenGeneral']); // Estadísticas planes
                Route::get('/ventas/planes-pago', [\App\Http\Controllers\VentaPlanPagoController::class, 'listarPlanesPago']); // Listar planes activos
                Route::get('/ventas', [\App\Http\Controllers\VentaController::class, 'index']);
                Route::get('/ventas/prendas-disponibles', [\App\Http\Controllers\VentaController::class, 'prendasEnVenta']);
                Route::get('/ventas/estadisticas', [\App\Http\Controllers\VentaController::class, 'estadisticas']);
                Route::get('/ventas/{id}/plan-pagos-pdf', [\App\Http\Controllers\VentaController::class, 'generarPDFPlanPagos']); // PDF Plan de Pagos
                Route::get('/ventas/{id}/recibo-pos', [\App\Http\Controllers\VentaController::class, 'generarReciboPOS']); // Recibo POS 80mm
                Route::get('/ventas/{id}', [\App\Http\Controllers\VentaController::class, 'show']);
                Route::get('/ventas/{id}/resumen-pagos', [\App\Http\Controllers\VentaController::class, 'resumenPagos']); // Resumen de pagos
                Route::post('/ventas', [\App\Http\Controllers\VentaController::class, 'store'])->middleware('periodo.abierto'); // NUEVO: crear venta multi-prenda
                Route::put('/ventas/{id}', [\App\Http\Controllers\VentaController::class, 'update'])->middleware('periodo.abierto');
                Route::patch('/ventas/{id}', [\App\Http\Controllers\VentaController::class, 'update'])->middleware('periodo.abierto');
                Route::post('/ventas/prendas/{id}/marcar-venta', [\App\Http\Controllers\VentaController::class, 'marcarParaVenta']);
                Route::post('/ventas/prendas/{id}/procesar', [\App\Http\Controllers\VentaController::class, 'procesarVenta'])->middleware('periodo.abierto'); // DEPRECADO
                Route::post('/ventas/{id}/abonos', [\App\Http\Controllers\VentaController::class, 'registrarAbono'])->middleware('periodo.abierto'); // Registrar abono/pago
                Route::post('/ventas/{id}/cancelar', [\App\Http\Controllers\VentaController::class, 'cancelar'])->middleware('periodo.abierto');
                Route::post('/ventas/{id}/pagos', [\App\Http\Controllers\VentaController::class, 'registrarPago'])->middleware('periodo.abierto'); // NUEVO: pagos adicionales
                Route::post('/ventas/{id}/certificar', [\App\Http\Controllers\VentaController::class, 'certificar']);
                Route::delete('/ventas/{id}', [\App\Http\Controllers\VentaController::class, 'destroy'])->middleware('periodo.abierto');

                // Planes de Pago de Ventas (Ventas a Crédito) — apartados/planes-pago ya definidos arriba
                Route::post('/ventas/{id}/generar-plan', [\App\Http\Controllers\VentaPlanPagoController::class, 'generarPlan']); // Generar plan de pagos
                Route::get('/ventas/{id}/plan-pago', [\App\Http\Controllers\VentaPlanPagoController::class, 'obtenerDetallePlan']); // Detalle del plan
                Route::post('/ventas/cuotas/pagar-multiple', [\App\Http\Controllers\VentaPlanPagoController::class, 'pagarMultipleCuotas']); // Pago múltiple de cuotas (antes de la ruta con {cuotaId})
                Route::post('/ventas/cuotas/{cuotaId}/pagar', [\App\Http\Controllers\VentaPlanPagoController::class, 'pagarCuota']); // Pagar cuota
                Route::get('/ventas/cuotas/{cuotaId}/recibo', [\App\Http\Controllers\VentaPlanPagoController::class, 'generarReciboCuota']); // Recibo PDF de pago de cuota
            });

            // Compras Directas
            Route::middleware('permiso:compras')->group(function () {
                Route::get('/compras', [CompraController::class, 'index']);
                Route::get('/compras/stats/general', [CompraController::class, 'stats']);
                Route::post('/compras', [CompraController::class, 'store'])->middleware('periodo.abierto');
                Route::get('/compras/{id}', [CompraController::class, 'show']);
                Route::put('/compras/{id}', [CompraController::class, 'update'])->middleware('periodo.abierto');
                Route::delete('/compras/{id}', [CompraController::class, 'destroy'])->middleware('periodo.abierto');
                Route::post('/compras/{id}/cancelar', [CompraController::class, 'cancel'])->middleware('periodo.abierto');
                Route::get('/compras/{id}/recibo-pdf', [CompraController::class, 'generarReciboPDF']);
                Route::get('/compras/{id}/contrato-pdf', [CompraController::class, 'generarContratoPDF']);
                Route::post('/compras/{id}/sincronizar-caja', [CompraController::class, 'sincronizarCaja']);
            });

            // Reportes de Compras
            Route::middleware('permiso:reportes')->group(function () {
                Route::get('/reportes/compras/pdf', [ReporteComprasController::class, 'generarPDF']);
            Route::get('/reportes/compras/excel', [ReporteComprasController::class, 'generarExcel']);
            Route::get('/reportes/compras/vista-previa', [ReporteComprasController::class, 'vistaPrevia']);

            // Reportes de Ventas
            Route::get('/reportes/ventas/vista-previa', [ReporteVentasController::class, 'vistaPrevia']);
            Route::get('/reportes/ventas/pdf', [ReporteVentasController::class, 'generarPDF']);
            Route::get('/reportes/ventas/excel', [ReporteVentasController::class, 'generarExcel']);

            // Reportes de Créditos
            Route::get('/reportes/creditos/vigentes/vista-previa', [ReporteCreditosController::class, 'vistaPrevia']);
            Route::get('/reportes/creditos/vigentes/pdf', [ReporteCreditosController::class, 'generarPDF']);
            Route::get('/reportes/creditos/vigentes/excel', [ReporteCreditosController::class, 'generarExcel']);

            // Reportes de Pagos de Empeños / Créditos por Día o Rango
            Route::get('/reportes/creditos/pagos/vista-previa', [ReporteCreditosController::class, 'vistaPreviaPagos']);
            Route::get('/reportes/creditos/pagos/pdf', [ReporteCreditosController::class, 'generarPDFPagos']);
            Route::get('/reportes/creditos/pagos/excel', [ReporteCreditosController::class, 'generarExcelPagos']);

            // Reportes Extendidos de Empeños (100% PHP: Empeños Diarios, Vencidos/Remate, Prendas en Custodia, Resumen Ejecutivo)
            Route::get('/reportes/empenos/diarios/vista-previa', [\App\Http\Controllers\ReporteEmpenosController::class, 'vistaPreviaEmpenosDiarios']);
            Route::get('/reportes/empenos/diarios/pdf', [\App\Http\Controllers\ReporteEmpenosController::class, 'generarPDFEmpenosDiarios']);
            Route::get('/reportes/empenos/diarios/excel', [\App\Http\Controllers\ReporteEmpenosController::class, 'generarExcelEmpenosDiarios']);

            Route::get('/reportes/empenos/vencidos/vista-previa', [\App\Http\Controllers\ReporteEmpenosController::class, 'vistaPreviaVencidos']);
            Route::get('/reportes/empenos/vencidos/pdf', [\App\Http\Controllers\ReporteEmpenosController::class, 'generarPDFVencidos']);
            Route::get('/reportes/empenos/vencidos/excel', [\App\Http\Controllers\ReporteEmpenosController::class, 'generarExcelVencidos']);

            Route::get('/reportes/empenos/custodia/vista-previa', [\App\Http\Controllers\ReporteEmpenosController::class, 'vistaPreviaCustodia']);
            Route::get('/reportes/empenos/custodia/pdf', [\App\Http\Controllers\ReporteEmpenosController::class, 'generarPDFCustodia']);
            Route::get('/reportes/empenos/custodia/excel', [\App\Http\Controllers\ReporteEmpenosController::class, 'generarExcelCustodia']);

            Route::get('/reportes/empenos/resumen-ejecutivo/vista-previa', [\App\Http\Controllers\ReporteEmpenosController::class, 'vistaPreviaResumenEjecutivo']);
            Route::get('/reportes/empenos/resumen-ejecutivo/pdf', [\App\Http\Controllers\ReporteEmpenosController::class, 'generarPDFResumenEjecutivo']);
            Route::get('/reportes/empenos/resumen-ejecutivo/excel', [\App\Http\Controllers\ReporteEmpenosController::class, 'generarExcelResumenEjecutivo']);

            Route::get('/reportes/empenos/refrendos/vista-previa', [\App\Http\Controllers\ReporteEmpenosController::class, 'vistaPreviaRefrendos']);
            Route::get('/reportes/empenos/refrendos/pdf', [\App\Http\Controllers\ReporteEmpenosController::class, 'generarPDFRefrendos']);
            Route::get('/reportes/empenos/refrendos/excel', [\App\Http\Controllers\ReporteEmpenosController::class, 'generarExcelRefrendos']);

            Route::get('/reportes/empenos/desempenos/vista-previa', [\App\Http\Controllers\ReporteEmpenosController::class, 'vistaPreviaDesempenos']);
            Route::get('/reportes/empenos/desempenos/pdf', [\App\Http\Controllers\ReporteEmpenosController::class, 'generarPDFDesempenos']);
            Route::get('/reportes/empenos/desempenos/excel', [\App\Http\Controllers\ReporteEmpenosController::class, 'generarExcelDesempenos']);

            Route::get('/reportes/empenos/rentabilidad-categoria/vista-previa', [\App\Http\Controllers\ReporteEmpenosController::class, 'vistaPreviaRentabilidadCategoria']);
            Route::get('/reportes/empenos/rentabilidad-categoria/pdf', [\App\Http\Controllers\ReporteEmpenosController::class, 'generarPDFRentabilidadCategoria']);
            Route::get('/reportes/empenos/rentabilidad-categoria/excel', [\App\Http\Controllers\ReporteEmpenosController::class, 'generarExcelRentabilidadCategoria']);

            Route::get('/reportes/empenos/arqueo-cajero/vista-previa', [\App\Http\Controllers\ReporteEmpenosController::class, 'vistaPreviaArqueoCajero']);
            Route::get('/reportes/empenos/arqueo-cajero/pdf', [\App\Http\Controllers\ReporteEmpenosController::class, 'generarPDFArqueoCajero']);
            Route::get('/reportes/empenos/arqueo-cajero/excel', [\App\Http\Controllers\ReporteEmpenosController::class, 'generarExcelArqueoCajero']);

            // Reportes Gerenciales, Cobranza y Auditoría (100% PHP: Vista Previa + Excel .xlsx + PDF DomPDF)
            Route::get('/reportes/empenos/antiguedad-cartera/vista-previa', [\App\Http\Controllers\ReporteGerencialController::class, 'vistaPreviaAntiguedadCartera']);
            Route::get('/reportes/empenos/antiguedad-cartera/pdf', [\App\Http\Controllers\ReporteGerencialController::class, 'generarPDFAntiguedadCartera']);
            Route::get('/reportes/empenos/antiguedad-cartera/excel', [\App\Http\Controllers\ReporteGerencialController::class, 'generarExcelAntiguedadCartera']);

            Route::get('/reportes/empenos/proximos-vencer/vista-previa', [\App\Http\Controllers\ReporteGerencialController::class, 'vistaPreviaProximosVencer']);
            Route::get('/reportes/empenos/proximos-vencer/pdf', [\App\Http\Controllers\ReporteGerencialController::class, 'generarPDFProximosVencer']);
            Route::get('/reportes/empenos/proximos-vencer/excel', [\App\Http\Controllers\ReporteGerencialController::class, 'generarExcelProximosVencer']);

            Route::get('/reportes/empenos/auditoria-descuentos/vista-previa', [\App\Http\Controllers\ReporteGerencialController::class, 'vistaPreviaAuditoriaDescuentos']);
            Route::get('/reportes/empenos/auditoria-descuentos/pdf', [\App\Http\Controllers\ReporteGerencialController::class, 'generarPDFAuditoriaDescuentos']);
            Route::get('/reportes/empenos/auditoria-descuentos/excel', [\App\Http\Controllers\ReporteGerencialController::class, 'generarExcelAuditoriaDescuentos']);

            Route::get('/reportes/empenos/remates-ventas/vista-previa', [\App\Http\Controllers\ReporteGerencialController::class, 'vistaPreviaRematesVentas']);
            Route::get('/reportes/empenos/remates-ventas/pdf', [\App\Http\Controllers\ReporteGerencialController::class, 'generarPDFRematesVentas']);
            Route::get('/reportes/empenos/remates-ventas/excel', [\App\Http\Controllers\ReporteGerencialController::class, 'generarExcelRematesVentas']);

            Route::get('/reportes/empenos/top-clientes/vista-previa', [\App\Http\Controllers\ReporteGerencialController::class, 'vistaPreviaTopClientes']);
            Route::get('/reportes/empenos/top-clientes/pdf', [\App\Http\Controllers\ReporteGerencialController::class, 'generarPDFTopClientes']);
            Route::get('/reportes/empenos/top-clientes/excel', [\App\Http\Controllers\ReporteGerencialController::class, 'generarExcelTopClientes']);

            Route::get('/reportes/empenos/comparativo-sucursales/vista-previa', [\App\Http\Controllers\ReporteGerencialController::class, 'vistaPreviaComparativoSucursales']);
            Route::get('/reportes/empenos/comparativo-sucursales/pdf', [\App\Http\Controllers\ReporteGerencialController::class, 'generarPDFComparativoSucursales']);
            Route::get('/reportes/empenos/comparativo-sucursales/excel', [\App\Http\Controllers\ReporteGerencialController::class, 'generarExcelComparativoSucursales']);

            Route::get('/reportes/empenos/paquete-gerencial/excel', [\App\Http\Controllers\ReporteGerencialController::class, 'generarPaqueteGerencialExcel']);

            // ========== SUITE INTEGRAL MICROSYSTEM PLUS (FASES 2-6: EXCEL .XLSX + PDF) ==========
            // Grupo 1: Recibos y Recibos Anulados
            Route::get('/reportes/caja/recibos/vista-previa', [\App\Http\Controllers\ReporteCarteraPrendariaController::class, 'vistaPreviaRecibos']);
            Route::get('/reportes/caja/recibos/pdf', [\App\Http\Controllers\ReporteCarteraPrendariaController::class, 'pdfRecibos']);
            Route::get('/reportes/caja/recibos/excel', [\App\Http\Controllers\ReporteCarteraPrendariaController::class, 'excelRecibos']);
            Route::get('/reportes/caja/recibos-anulados/vista-previa', [\App\Http\Controllers\ReporteCarteraPrendariaController::class, 'vistaPreviaRecibosAnulados']);
            Route::get('/reportes/caja/recibos-anulados/pdf', [\App\Http\Controllers\ReporteCarteraPrendariaController::class, 'pdfRecibosAnulados']);
            Route::get('/reportes/caja/recibos-anulados/excel', [\App\Http\Controllers\ReporteCarteraPrendariaController::class, 'excelRecibosAnulados']);

            // Grupo 2 y 3: Cartera LTV + Semáforo, Arqueo Físico Bóveda, Valuadores, Custodia/Almacenaje
            Route::get('/reportes/cartera/garantia-ltv/vista-previa', [\App\Http\Controllers\ReporteCarteraPrendariaController::class, 'vistaPreviaCarteraLtv']);
            Route::get('/reportes/cartera/garantia-ltv/pdf', [\App\Http\Controllers\ReporteCarteraPrendariaController::class, 'pdfCarteraLtv']);
            Route::get('/reportes/cartera/garantia-ltv/excel', [\App\Http\Controllers\ReporteCarteraPrendariaController::class, 'excelCarteraLtv']);

            Route::get('/reportes/prendas/arqueo-boveda/vista-previa', [\App\Http\Controllers\ReporteCarteraPrendariaController::class, 'vistaPreviaArqueoBoveda']);
            Route::get('/reportes/prendas/arqueo-boveda/pdf', [\App\Http\Controllers\ReporteCarteraPrendariaController::class, 'pdfArqueoBoveda']);
            Route::get('/reportes/prendas/arqueo-boveda/excel', [\App\Http\Controllers\ReporteCarteraPrendariaController::class, 'excelArqueoBoveda']);

            Route::get('/reportes/prendas/valuadores/vista-previa', [\App\Http\Controllers\ReporteCarteraPrendariaController::class, 'vistaPreviaValuadores']);
            Route::get('/reportes/prendas/valuadores/pdf', [\App\Http\Controllers\ReporteCarteraPrendariaController::class, 'pdfValuadores']);
            Route::get('/reportes/prendas/valuadores/excel', [\App\Http\Controllers\ReporteCarteraPrendariaController::class, 'excelValuadores']);

            Route::get('/reportes/prendas/custodia-almacenaje/vista-previa', [\App\Http\Controllers\ReporteCarteraPrendariaController::class, 'vistaPreviaCustodiaAlmacenaje']);
            Route::get('/reportes/prendas/custodia-almacenaje/pdf', [\App\Http\Controllers\ReporteCarteraPrendariaController::class, 'pdfCustodiaAlmacenaje']);
            Route::get('/reportes/prendas/custodia-almacenaje/excel', [\App\Http\Controllers\ReporteCarteraPrendariaController::class, 'excelCustodiaAlmacenaje']);

            // Grupo 4: Estructura y Estadísticos de Cartera (json / pdf / excel)
            Route::get('/reportes/estadisticos/rango-montos/{formato?}', [\App\Http\Controllers\ReporteEstadisticoController::class, 'rangoMontos'])->where('formato', 'json|pdf|excel');
            Route::get('/reportes/estadisticos/plazo-frecuencia/{formato?}', [\App\Http\Controllers\ReporteEstadisticoController::class, 'plazoFrecuencia'])->where('formato', 'json|pdf|excel');
            Route::get('/reportes/estadisticos/tipo-operacion/{formato?}', [\App\Http\Controllers\ReporteEstadisticoController::class, 'tipoOperacion'])->where('formato', 'json|pdf|excel');
            Route::get('/reportes/estadisticos/ubicacion-geografica/{formato?}', [\App\Http\Controllers\ReporteEstadisticoController::class, 'ubicacionGeografica'])->where('formato', 'json|pdf|excel');
            Route::get('/reportes/estadisticos/edad-sexo/{formato?}', [\App\Http\Controllers\ReporteEstadisticoController::class, 'edadSexo'])->where('formato', 'json|pdf|excel');

            // Grupo 5: Documentos Operativos por Crédito (Estado de Cuenta, Kardex Excel, Actas PDF)
            Route::get('/reportes/documentos/estado-cuenta/{creditoId}/pdf', [\App\Http\Controllers\ReporteEstadisticoController::class, 'estadoCuentaPdf']);
            Route::get('/reportes/documentos/estado-cuenta/{creditoId}/excel', [\App\Http\Controllers\ReporteEstadisticoController::class, 'estadoCuentaExcel']);
            Route::get('/reportes/documentos/acta-liberacion/{creditoId}/pdf', [\App\Http\Controllers\ReporteEstadisticoController::class, 'actaLiberacionPdf']);
            Route::get('/reportes/documentos/acta-adjudicacion/{creditoId}/pdf', [\App\Http\Controllers\ReporteEstadisticoController::class, 'actaAdjudicacionPdf']);

            // Grupo 6: Contabilidad (.xlsx), Flujo Efectivo, Libro Bancos, Caja Chica, SAT/FEL, PLA/IVE, Buró
            Route::get('/reportes/contabilidad/flujo-efectivo/{formato?}', [\App\Http\Controllers\ReporteBancosFiscalController::class, 'flujoEfectivo'])->where('formato', 'json|pdf|excel');
            Route::get('/reportes/contabilidad/libro-bancos/{formato?}', [\App\Http\Controllers\ReporteBancosFiscalController::class, 'libroBancos'])->where('formato', 'json|pdf|excel');
            Route::get('/reportes/contabilidad/caja-chica/{formato?}', [\App\Http\Controllers\ReporteBancosFiscalController::class, 'cajaChica'])->where('formato', 'json|pdf|excel');
            Route::get('/reportes/contabilidad/balance-comprobacion/excel', [\App\Http\Controllers\ReporteBancosFiscalController::class, 'balanceComprobacionExcel']);
            Route::get('/reportes/contabilidad/estado-resultados/excel', [\App\Http\Controllers\ReporteBancosFiscalController::class, 'estadoResultadosExcel']);
            Route::get('/reportes/contabilidad/balance-general/excel', [\App\Http\Controllers\ReporteBancosFiscalController::class, 'balanceGeneralExcel']);
            Route::get('/reportes/fiscal/libro-ventas/{formato?}', [\App\Http\Controllers\ReporteBancosFiscalController::class, 'libroVentasFel'])->where('formato', 'json|pdf|excel');
            Route::get('/reportes/fiscal/libro-compras/{formato?}', [\App\Http\Controllers\ReporteBancosFiscalController::class, 'libroComprasFel'])->where('formato', 'json|pdf|excel');
            Route::get('/reportes/cumplimiento/monitoreo-transaccional/{formato?}', [\App\Http\Controllers\ReporteBancosFiscalController::class, 'monitoreoTransaccional'])->where('formato', 'json|pdf|excel');
            Route::get('/reportes/cumplimiento/buro-credito/excel', [\App\Http\Controllers\ReporteBancosFiscalController::class, 'buroCreditoExcel']);
            Route::get('/reportes/cumplimiento/buro/config', [\App\Http\Controllers\BuroCreditoController::class, 'configuracion']);
            Route::put('/reportes/cumplimiento/buro/config', [\App\Http\Controllers\BuroCreditoController::class, 'guardarConfiguracion']);
            Route::post('/reportes/cumplimiento/buro/crediref', [\App\Http\Controllers\BuroCreditoController::class, 'crediref']);
            Route::post('/reportes/cumplimiento/buro/transunion', [\App\Http\Controllers\BuroCreditoController::class, 'transunion']);
            });

            // Cotizaciones
            Route::middleware('permiso:cotizaciones')->group(function () {
                Route::get('/cotizaciones', [\App\Http\Controllers\CotizacionController::class, 'index']);
                Route::post('/cotizaciones', [\App\Http\Controllers\CotizacionController::class, 'store']);
                Route::get('/cotizaciones/{id}', [\App\Http\Controllers\CotizacionController::class, 'show']);
                Route::put('/cotizaciones/{id}', [\App\Http\Controllers\CotizacionController::class, 'update']);
                Route::delete('/cotizaciones/{id}', [\App\Http\Controllers\CotizacionController::class, 'destroy']);
                Route::get('/cotizaciones/{id}/pdf', [\App\Http\Controllers\CotizacionController::class, 'generarPDF']);
                Route::post('/cotizaciones/{id}/convertir', [\App\Http\Controllers\CotizacionController::class, 'convertirAVenta']);
            });

            // Caja
            Route::middleware('permiso:caja')->group(function () {
                Route::get('/cajas', [CajaController::class, 'index']);
                Route::get('/cajas/check-estado', [CajaController::class, 'checkEstado']);
                Route::get('/cajas/todas-abiertas', [CajaController::class, 'todasAbiertas']);
                Route::post('/cajas/abrir', [CajaController::class, 'abrir'])->middleware('periodo.abierto');
                Route::post('/cajas/{id}/cerrar', [CajaController::class, 'cerrar'])->middleware('periodo.abierto');
                // Nuevo endpoint REST para cierre de caja con opción de envío a bóveda
                Route::post('/cash-registers/{id}/close', [CajaController::class, 'closeWithVault'])->middleware('periodo.abierto');
                Route::get('/cajas/{id}/detalle', [CajaController::class, 'detalleCaja']);
                Route::get('/cajas/{id}/movimientos', [CajaController::class, 'getMovimientos']);
                Route::post('/cajas/movimientos', [CajaController::class, 'registrarMovimiento'])->middleware('periodo.abierto');
                Route::post('/cajas/movimientos/{id}/anular', [CajaController::class, 'anularMovimiento'])->middleware('periodo.abierto');
            });

            // Integración Caja-Bóveda: aprobación de movimientos pendientes (modo integrado)
            Route::middleware('permiso:boveda')->group(function () {
                Route::get('/boveda/movimientos-caja-pendientes', [BovedaController::class, 'movimientosCajaPendientes']);
                Route::post('/boveda/movimientos-caja-pendientes/{id}/aprobar', [BovedaController::class, 'aprobarMovimientoCaja'])->middleware('periodo.abierto');
                Route::post('/boveda/movimientos-caja-pendientes/{id}/rechazar', [BovedaController::class, 'rechazarMovimientoCaja']);
            });

            // Otros Gastos (tipos + movimientos diarios que afectan caja)
            Route::middleware('permiso:otros_gastos')->group(function () {
                Route::get('/otros-gastos/tipos', [OtrosGastosController::class, 'indexTipos']);
                Route::post('/otros-gastos/tipos', [OtrosGastosController::class, 'storeTipo']);
                Route::put('/otros-gastos/tipos/{id}', [OtrosGastosController::class, 'updateTipo']);
                Route::delete('/otros-gastos/tipos/{id}', [OtrosGastosController::class, 'destroyTipo']);
                Route::get('/otros-gastos/movimientos', [OtrosGastosController::class, 'indexMovimientos']);
                Route::post('/otros-gastos/movimientos', [OtrosGastosController::class, 'storeMovimiento'])->middleware('periodo.abierto');
                Route::post('/otros-gastos/movimientos/{id}/anular', [OtrosGastosController::class, 'anularMovimiento'])->middleware('periodo.abierto');
                Route::get('/otros-gastos/resumen-mes', [OtrosGastosController::class, 'resumenMes']);
            });
            Route::middleware('permiso:caja')->group(function () {
                Route::put('/cajas/{id}', [CajaController::class, 'update'])->middleware('periodo.abierto');
                Route::patch('/cajas/{id}', [CajaController::class, 'update'])->middleware('periodo.abierto');
            });

            // Reportes de Caja
            Route::middleware('permiso:reportes')->group(function () {
                Route::get('/reportes/caja/movimientos', [ReporteCajaController::class, 'reporteMovimientos']);
                Route::get('/reportes/caja/consolidado', [ReporteCajaController::class, 'consolidado']);
                Route::post('/reportes/caja/pdf', [ReporteCajaController::class, 'reportePDF']);
                Route::post('/reportes/caja/consolidado-pdf', [ReporteCajaController::class, 'consolidadoPDF']);
                Route::get('/reportes/caja/excel', [ReporteCajaController::class, 'exportarExcel']);
            });

            // Denominaciones y Monedas
            Route::get('/denominaciones', [DenominacionController::class, 'index']);
            Route::get('/denominaciones/moneda-base', [DenominacionController::class, 'getMonedaBase']);
            Route::get('/denominaciones/moneda/{monedaId}', [DenominacionController::class, 'getDenominacionesByMoneda']);
            Route::post('/denominaciones/monedas', [DenominacionController::class, 'createMoneda']);
            Route::post('/denominaciones', [DenominacionController::class, 'createDenominacion']);
            Route::put('/denominaciones/{id}', [DenominacionController::class, 'update']);
            Route::patch('/denominaciones/{id}', [DenominacionController::class, 'update']);
            Route::delete('/denominaciones/{id}', [DenominacionController::class, 'destroy']);
            Route::post('/denominaciones/{id}/toggle', [DenominacionController::class, 'toggleDenominacion']);

            // Recibos (actualización y eliminación)
            Route::middleware('permiso:recibos')->group(function () {
                Route::put('/recibos/{id}', [ReciboController::class, 'update'])->middleware('periodo.abierto');
                Route::patch('/recibos/{id}', [ReciboController::class, 'update'])->middleware('periodo.abierto');
                Route::delete('/recibos/{id}', [ReciboController::class, 'destroy'])->middleware('periodo.abierto');
            });

            // ========== CONFIGURACIONES DEL SISTEMA Y PLANTILLAS (EXCLUSIVO SUPERADMIN) ==========
            Route::middleware(['superadmin'])->group(function () {
                Route::get('/configuraciones-sistema', [ConfiguracionSistemaController::class, 'index']);
                Route::get('/configuraciones-sistema/cash-vault-integration', [ConfiguracionSistemaController::class, 'cashVaultIntegration']);
                Route::post('/configuraciones-sistema/cash-vault-integration/toggle', [ConfiguracionSistemaController::class, 'toggleCashVaultIntegration']);
                Route::get('/configuraciones-sistema/{clave}', [ConfiguracionSistemaController::class, 'show']);
                Route::put('/configuraciones-sistema', [ConfiguracionSistemaController::class, 'update']);

                // Plantillas de documentos, logos e identidad de empresa (TB_DOCS)
                Route::get('/configuracion/documentos', [DocumentoConfiguracionController::class, 'index']);
                Route::post('/configuracion/documentos', [DocumentoConfiguracionController::class, 'store']);
                Route::put('/configuracion/documentos/{id}', [DocumentoConfiguracionController::class, 'updateDocumento']);
                Route::post('/configuracion/logo', [DocumentoConfiguracionController::class, 'subirLogo']);
                Route::post('/configuracion/seleccionar-logo', [DocumentoConfiguracionController::class, 'seleccionarLogo']);
                Route::post('/configuracion/empresa', [DocumentoConfiguracionController::class, 'updateEmpresa']);
                Route::get('/configuracion/documentos/{id}/preview', [DocumentoConfiguracionController::class, 'preview']);
            });

        }); // FIN DEL GRUPO DE RUTAS CON SCOPE DE SUCURSAL
    });

    // 🔒 Rutas de Descargas con Rate Limiting y Autenticación
    Route::middleware(['auth:sanctum', 'throttle.downloads'])->group(function () {
        // Rutas específicas de exportar ANTES de las rutas con parámetros {id}
        Route::middleware('permiso:ventas')->group(function () {
            Route::get('/ventas/exportar/excel', [\App\Http\Controllers\VentaController::class, 'exportarExcel']);
            Route::get('/ventas/exportar/pdf', [\App\Http\Controllers\VentaController::class, 'exportarPDF']);
            Route::get('/ventas/{id}/pdf', [\App\Http\Controllers\VentaController::class, 'generarPDF']);
        });
        Route::middleware('permiso:creditos')->group(function () {
            Route::get('/creditos-prendarios/{id}/plan-pagos/pdf', [CreditoPrendarioController::class, 'descargarPlanPagos']);
            Route::get('/creditos-prendarios/{id}/contrato/pdf', [CreditoPrendarioController::class, 'descargarContrato']);
            Route::get('/creditos-prendarios/{id}/recibo/pdf', [CreditoPrendarioController::class, 'descargarRecibo']);
            Route::get('/creditos-prendarios/{id}/historial-pagos/pdf', [CreditoPrendarioController::class, 'descargarHistorialPagos']);
        });
        Route::get('/recibos/{id}/pdf', [ReciboController::class, 'generarPDF'])->middleware('permiso:recibos');
        Route::get('/reportes/caja/excel', [ReporteCajaController::class, 'exportarExcel'])->middleware('permiso:reportes');
        Route::middleware('permiso:boveda')->group(function () {
            Route::get('/bovedas/exportar', [BovedaController::class, 'exportarBovedas']);
            Route::get('/bovedas/consolidacion/exportar', [BovedaController::class, 'exportarConsolidacion']);
            Route::get('/bovedas/consolidacion/pdf', [BovedaController::class, 'exportarConsolidacionPDF']);
            Route::get('/bovedas/{id}/exportar-movimientos', [BovedaController::class, 'exportarMovimientos']);
            Route::get('/bovedas/{id}/exportar-movimientos-pdf', [BovedaController::class, 'exportarMovimientosPDF']);
        });
    });

        // Rutas del Chatbot IA (requiere autenticación con rate limiting)
        Route::middleware(['auth:sanctum', 'throttle:30,1'])->prefix('chatbot')->group(function () {
            Route::post('/consultar', [\App\Http\Controllers\ChatbotController::class, 'consultar']);
            Route::get('/estadisticas', [\App\Http\Controllers\ChatbotController::class, 'estadisticas']);
        });

        // ==================== CONTABILIDAD ====================
        Route::middleware('auth:sanctum')->prefix('contabilidad')->group(function () {
            Route::middleware('permiso:contabilidad')->group(function () {
                // Estado y diagnóstico de contabilidad
                Route::get('/estado-sistema', [ContabilidadController::class, 'estadoSistema']);

                // Dashboard contable
                Route::get('/dashboard', [ContabilidadController::class, 'dashboard']);

                // Plan de cuentas (Nomenclatura)
                Route::get('/nomenclatura', [ContabilidadController::class, 'nomenclatura']);
                Route::get('/nomenclatura/arbol', [ContabilidadController::class, 'nomenclaturaArbol']);
                Route::post('/nomenclatura', [ContabilidadController::class, 'crearCuenta']);
                Route::put('/nomenclatura/{id}', [ContabilidadController::class, 'actualizarCuenta']);

                // Tipos de póliza
                Route::get('/tipos-poliza', [ContabilidadController::class, 'tiposPoliza']);

                // Libro Diario (Asientos)
                Route::get('/diario', [ContabilidadController::class, 'diario']);
                Route::post('/diario', [DiarioContableController::class, 'store'])->middleware('periodo.abierto');
                Route::get('/diario/{id}', [DiarioContableController::class, 'show']);
                Route::get('/diario/{id}/pdf', [DiarioContableController::class, 'descargarPdf']);
                Route::put('/diario/{id}', [DiarioContableController::class, 'update'])->middleware('periodo.abierto');
                Route::delete('/diario/{id}', [DiarioContableController::class, 'destroy'])->middleware('periodo.abierto');
                Route::post('/diario/{id}/anular', [DiarioContableController::class, 'anular'])->middleware('periodo.abierto');

                // Balance de comprobación
                Route::get('/balance-comprobacion', [ContabilidadController::class, 'balanceComprobacion']);
                Route::get('/balance-comprobacion/pdf', [ContabilidadController::class, 'balanceComprobacionPdf']);

                // Libro Mayor
                Route::get('/libro-mayor', [ContabilidadController::class, 'libroMayor']);
                Route::get('/libro-mayor/pdf', [ContabilidadController::class, 'libroMayorPdf']);

                // Reportes PDF
                Route::get('/libro-diario/pdf', [ContabilidadController::class, 'libroDiarioPdf']);
                Route::get('/libro-diario/excel', [ContabilidadController::class, 'libroDiarioExcel']);

                // Estado de Resultados
                Route::get('/estado-resultados', [ContabilidadController::class, 'estadoResultados']);
                Route::get('/estado-resultados/pdf', [ContabilidadController::class, 'estadoResultadosPdf']);

                // Balance General
                Route::get('/balance-general', [ContabilidadController::class, 'balanceGeneral']);
                Route::get('/balance-general/pdf', [ContabilidadController::class, 'balanceGeneralPdf']);
            });

            // ========== CONTABILIDAD AVANZADA (FASE 1: CIERRES, FUENTES, PLANTILLAS, COMPARATIVOS) ==========
            Route::middleware(['modulo:contabilidad', 'permiso:contabilidad'])->group(function () {
                Route::get('/meses', [\App\Http\Controllers\ContabilidadAvanzadaController::class, 'listarMeses']);
                Route::post('/meses/cerrar', [\App\Http\Controllers\ContabilidadAvanzadaController::class, 'cerrarMes'])->middleware('permiso:contabilidad,cerrar_mes');
                Route::post('/meses/reabrir', [\App\Http\Controllers\ContabilidadAvanzadaController::class, 'reabrirMes'])->middleware('permiso:contabilidad,reabrir_mes');
                Route::get('/fuentes-fondos', [\App\Http\Controllers\ContabilidadAvanzadaController::class, 'listarFuentesFondos']);
                Route::post('/fuentes-fondos', [\App\Http\Controllers\ContabilidadAvanzadaController::class, 'guardarFuenteFondo']);
                Route::put('/fuentes-fondos/{id}', [\App\Http\Controllers\ContabilidadAvanzadaController::class, 'actualizarFuenteFondo']);
                Route::post('/fuentes-fondos/{id}/toggle', [\App\Http\Controllers\ContabilidadAvanzadaController::class, 'toggleFuenteFondo']);
                Route::get('/plantillas-poliza', [\App\Http\Controllers\ContabilidadAvanzadaController::class, 'listarPlantillas']);
                Route::post('/plantillas-poliza', [\App\Http\Controllers\ContabilidadAvanzadaController::class, 'guardarPlantilla']);
                Route::put('/plantillas-poliza/{id}', [\App\Http\Controllers\ContabilidadAvanzadaController::class, 'actualizarPlantilla']);
                Route::post('/plantillas-poliza/{id}/toggle', [\App\Http\Controllers\ContabilidadAvanzadaController::class, 'togglePlantilla']);
                Route::post('/plantillas-poliza/{id}/generar', [\App\Http\Controllers\ContabilidadAvanzadaController::class, 'generarPartidaDesdePlantilla'])->middleware('periodo.abierto');
                Route::get('/estado-resultados-comparativo/{formato?}', [\App\Http\Controllers\ContabilidadAvanzadaController::class, 'estadoResultadosComparativo'])->where('formato', 'json|pdf|excel');
                Route::get('/balance-general-comparativo/{formato?}', [\App\Http\Controllers\ContabilidadAvanzadaController::class, 'balanceGeneralComparativo'])->where('formato', 'json|pdf|excel');
                Route::get('/estado-cambios-patrimonio/{formato?}', [\App\Http\Controllers\ContabilidadAvanzadaController::class, 'estadoCambiosPatrimonio'])->where('formato', 'json|pdf|excel');
                Route::get('/flujo-efectivo/{formato?}', [\App\Http\Controllers\ContabilidadAvanzadaController::class, 'flujoEfectivo'])->where('formato', 'json|pdf|excel');
                Route::get('/partida-consolidada/{formato?}', [\App\Http\Controllers\ContabilidadAvanzadaController::class, 'partidaConsolidada'])->where('formato', 'json|pdf|excel');
                Route::get('/retenciones-isr/{formato?}', [\App\Http\Controllers\ContabilidadAvanzadaController::class, 'retencionesIsrPorPagar'])->where('formato', 'json|pdf|excel');
            });

            // ========== MÓDULO DE BANCOS COMPLETO (FASE 2: CATÁLOGO, CUENTAS, CHEQUES, COMPENSACIÓN, CONCILIACIÓN) ==========
            Route::prefix('bancos-operacion')->middleware(['modulo:bancos', 'permiso:bancos', 'periodo.abierto'])->group(function () {
                Route::get('/catalogo-bancos', [\App\Http\Controllers\BancoOperacionController::class, 'listarBancos']);
                Route::post('/catalogo-bancos', [\App\Http\Controllers\BancoOperacionController::class, 'guardarBanco']);
                Route::put('/catalogo-bancos/{id}', [\App\Http\Controllers\BancoOperacionController::class, 'actualizarBanco']);
                Route::post('/catalogo-bancos/{id}/toggle', [\App\Http\Controllers\BancoOperacionController::class, 'toggleBanco']);
                Route::delete('/catalogo-bancos/{id}', [\App\Http\Controllers\BancoOperacionController::class, 'eliminarBanco']);

                Route::get('/cuentas', [\App\Http\Controllers\BancoOperacionController::class, 'listarCuentas']);
                Route::post('/cuentas', [\App\Http\Controllers\BancoOperacionController::class, 'guardarCuenta']);
                Route::put('/cuentas/{id}', [\App\Http\Controllers\BancoOperacionController::class, 'actualizarCuenta']);
                Route::post('/cuentas/{id}/toggle', [\App\Http\Controllers\BancoOperacionController::class, 'toggleCuenta']);
                Route::delete('/cuentas/{id}', [\App\Http\Controllers\BancoOperacionController::class, 'eliminarCuenta']);

                Route::get('/saldos-iniciales', [\App\Http\Controllers\BancoOperacionController::class, 'listarSaldosIniciales']);
                Route::post('/saldos-iniciales', [\App\Http\Controllers\BancoOperacionController::class, 'guardarSaldoInicial']);
                Route::put('/saldos-iniciales/{id}', [\App\Http\Controllers\BancoOperacionController::class, 'actualizarSaldoInicial']);
                Route::delete('/saldos-iniciales/{id}', [\App\Http\Controllers\BancoOperacionController::class, 'eliminarSaldoInicial']);

                Route::get('/catalogo-cheques', [\App\Http\Controllers\BancoOperacionController::class, 'listarCatalogoCheques']);
                Route::post('/catalogo-cheques', [\App\Http\Controllers\BancoOperacionController::class, 'guardarCatalogoCheque']);
                Route::put('/catalogo-cheques/{id}', [\App\Http\Controllers\BancoOperacionController::class, 'actualizarCatalogoCheque']);
                Route::delete('/catalogo-cheques/{id}', [\App\Http\Controllers\BancoOperacionController::class, 'eliminarCatalogoCheque']);

                Route::get('/cheques/siguiente-numero', [\App\Http\Controllers\BancoOperacionController::class, 'siguienteNumeroCheque']);
                Route::get('/movimientos', [\App\Http\Controllers\BancoOperacionController::class, 'listarMovimientos']);
                Route::post('/movimientos', [\App\Http\Controllers\BancoOperacionController::class, 'registrarMovimiento']);
                Route::get('/movimientos/{id}', [\App\Http\Controllers\BancoOperacionController::class, 'verMovimiento']);
                Route::put('/movimientos/{id}', [\App\Http\Controllers\BancoOperacionController::class, 'actualizarMovimiento']);
                Route::delete('/movimientos/{id}', [\App\Http\Controllers\BancoOperacionController::class, 'eliminarMovimiento']);
                Route::post('/movimientos/{id}/imprimir', [\App\Http\Controllers\BancoOperacionController::class, 'imprimirCheque']);
                Route::post('/movimientos/{id}/entregar', [\App\Http\Controllers\BancoOperacionController::class, 'marcarEntregado']);
                Route::post('/movimientos/{id}/anular', [\App\Http\Controllers\BancoOperacionController::class, 'anularMovimiento']);
                Route::post('/movimientos/{id}/reponer', [\App\Http\Controllers\BancoOperacionController::class, 'reponerCheque']);
                Route::get('/movimientos/{id}/cheque-pdf', [\App\Http\Controllers\BancoOperacionController::class, 'chequeVoucherPdf']);

                Route::get('/plantillas-cheque', [\App\Http\Controllers\BancoOperacionController::class, 'listarPlantillasCheque']);
                Route::post('/plantillas-cheque', [\App\Http\Controllers\BancoOperacionController::class, 'guardarPlantillaCheque']);
                Route::put('/plantillas-cheque/{id}', [\App\Http\Controllers\BancoOperacionController::class, 'actualizarPlantillaCheque']);
                Route::delete('/plantillas-cheque/{id}', [\App\Http\Controllers\BancoOperacionController::class, 'eliminarPlantillaCheque']);
                Route::get('/plantillas-cheque/{id}/hoja-prueba/pdf', [\App\Http\Controllers\BancoOperacionController::class, 'hojaPruebaPlantillaPdf']);

                Route::get('/cheques-recibidos', [\App\Http\Controllers\BancoOperacionController::class, 'listarChequesRecibidos']);
                Route::post('/cheques-recibidos', [\App\Http\Controllers\BancoOperacionController::class, 'registrarChequeRecibido']);
                Route::post('/cheques-recibidos/{id}/resolver', [\App\Http\Controllers\BancoOperacionController::class, 'resolverChequeRecibido']);

                Route::get('/conciliacion/vista-previa', [\App\Http\Controllers\BancoOperacionController::class, 'vistaPreviaConciliacion']);
                Route::get('/conciliacion/movimientos', [\App\Http\Controllers\BancoOperacionController::class, 'movimientosConciliacion']);
                Route::get('/conciliacion/cheques-anteriores', [\App\Http\Controllers\BancoOperacionController::class, 'chequesAnterioresConciliacion']);
                Route::post('/conciliacion', [\App\Http\Controllers\BancoOperacionController::class, 'guardarConciliacion']);
                Route::get('/conciliacion/historial', [\App\Http\Controllers\BancoOperacionController::class, 'historialConciliaciones']);
                Route::get('/conciliacion/{id}', [\App\Http\Controllers\BancoOperacionController::class, 'verConciliacion'])->whereNumber('id');
                Route::get('/conciliacion/{id}/{formato}', [\App\Http\Controllers\BancoOperacionController::class, 'exportarConciliacion'])->where('formato', 'pdf|excel');

                Route::get('/reportes/libro-bancos/{formato?}', [\App\Http\Controllers\BancoOperacionController::class, 'reporteLibroBancos'])->where('formato', 'json|pdf|excel');
                Route::get('/reportes/resumen-saldos/{formato?}', [\App\Http\Controllers\BancoOperacionController::class, 'reporteResumenSaldos'])->where('formato', 'json|pdf|excel');
            });

            // ========== FASE 3: PROVEEDORES, COMPRAS OPERATIVAS, CXP, FEL NCRE Y RETENCIONES ==========
            Route::prefix('proveedores')->middleware(['modulo:compras_operativas', 'permiso:proveedores'])->group(function () {
                Route::get('/', [\App\Http\Controllers\ComprasOperativasController::class, 'listarProveedores']);
                Route::post('/', [\App\Http\Controllers\ComprasOperativasController::class, 'guardarProveedor']);
                Route::put('/{id}', [\App\Http\Controllers\ComprasOperativasController::class, 'actualizarProveedor']);
                Route::post('/{id}/toggle', [\App\Http\Controllers\ComprasOperativasController::class, 'toggleProveedor']);
            });
            Route::prefix('compras-operativas')->middleware(['modulo:compras_operativas', 'permiso:compras_operativas', 'periodo.abierto'])->group(function () {
                Route::get('/', [\App\Http\Controllers\ComprasOperativasController::class, 'listarComprasOperativas']);
                Route::post('/', [\App\Http\Controllers\ComprasOperativasController::class, 'registrarCompraOperativa']);
                Route::post('/importar-xml', [\App\Http\Controllers\ComprasOperativasController::class, 'importarXml']);
                Route::post('/{id}/anular', [\App\Http\Controllers\ComprasOperativasController::class, 'anularCompraOperativa']);
                Route::post('/{id}/abonos', [\App\Http\Controllers\ComprasOperativasController::class, 'abonarCxP']);
                Route::get('/cxp/antiguedad/{formato?}', [\App\Http\Controllers\ComprasOperativasController::class, 'antiguedadCxP'])->where('formato', 'json|pdf|excel');
            });
            Route::middleware(['modulo:compras_operativas', 'permiso:compras_operativas'])->group(function () {
                Route::get('/fel/ventas-certificadas', [\App\Http\Controllers\ComprasOperativasController::class, 'listarVentasCertificadas']);
                Route::get('/fel/notas-credito', [\App\Http\Controllers\ComprasOperativasController::class, 'listarNotasCreditoFel']);
                Route::post('/fel/notas-credito', [\App\Http\Controllers\ComprasOperativasController::class, 'registrarNotaCreditoFel'])->middleware('periodo.abierto');
                Route::post('/fel/notas-credito/{ventaId}/certificar', [\App\Http\Controllers\ComprasOperativasController::class, 'certificarNotaCreditoPorVenta'])->middleware('periodo.abierto');
                Route::get('/fel/notas-credito/{id}/pdf', [\App\Http\Controllers\ComprasOperativasController::class, 'notaCreditoPdf']);
                Route::post('/fel/facturas/{ventaId}/anular', [\App\Http\Controllers\ComprasOperativasController::class, 'anularDteFactura'])->middleware('periodo.abierto');
                Route::get('/fiscal/retenciones', [\App\Http\Controllers\ComprasOperativasController::class, 'listarRetenciones']);
                Route::post('/fiscal/retenciones', [\App\Http\Controllers\ComprasOperativasController::class, 'registrarRetencion'])->middleware('periodo.abierto');
                Route::get('/fiscal/retenciones/{formato}', [\App\Http\Controllers\ComprasOperativasController::class, 'exportarRetenciones'])->where('formato', 'pdf|excel');
            });

            // ========== FASE 4: ACTIVOS FIJOS PROPIOS + PUENTE DEPRECIABLE + 14 REPORTES ==========
            Route::prefix('activos-fijos')->middleware(['modulo:activos_fijos', 'permiso:activos_fijos', 'periodo.abierto'])->group(function () {
                Route::get('/categorias', [\App\Http\Controllers\ActivoFijoController::class, 'listarCategorias']);
                Route::post('/categorias', [\App\Http\Controllers\ActivoFijoController::class, 'guardarCategoria']);
                Route::put('/categorias/{id}', [\App\Http\Controllers\ActivoFijoController::class, 'actualizarCategoria']);
                Route::get('/bandeja-pendientes', [\App\Http\Controllers\ActivoFijoController::class, 'listarBandejaPendientes']);
                Route::post('/bandeja-pendientes/{id}/descartar', [\App\Http\Controllers\ActivoFijoController::class, 'descartarPendiente']);
                Route::get('/plantilla-excel', [\App\Http\Controllers\ActivoFijoController::class, 'plantillaExcel']);
                Route::post('/importar-excel', [\App\Http\Controllers\ActivoFijoController::class, 'importarExcel']);
                Route::get('/movimientos', [\App\Http\Controllers\ActivoFijoController::class, 'listarMovimientos']);
                Route::get('/reportes/{reporte}/{formato?}', [\App\Http\Controllers\ActivoFijoReporteController::class, 'reporte'])->where('formato', 'json|pdf|excel');
                Route::get('/', [\App\Http\Controllers\ActivoFijoController::class, 'listarActivos']);
                Route::post('/', [\App\Http\Controllers\ActivoFijoController::class, 'guardarActivo']);
                Route::put('/{id}', [\App\Http\Controllers\ActivoFijoController::class, 'actualizarActivo']);
                Route::post('/{id}/movimientos', [\App\Http\Controllers\ActivoFijoController::class, 'registrarMovimiento']);
                Route::post('/depreciacion', [\App\Http\Controllers\ActivoFijoController::class, 'ejecutarDepreciacion']);
                Route::get('/{id}/proyeccion-50', [\App\Http\Controllers\ActivoFijoController::class, 'proyeccion50']);
                Route::get('/{id}/tarjeta-responsabilidad/pdf', [\App\Http\Controllers\ActivoFijoController::class, 'tarjetaResponsabilidadPdf']);
            });

            // ========== FASE 5: NÓMINAS / RRHH GUATEMALA ==========
            Route::prefix('nominas')->middleware(['modulo:nominas', 'permiso:nominas', 'periodo.abierto'])->group(function () {
                Route::get('/departamentos', [\App\Http\Controllers\NominaController::class, 'listarDepartamentos']);
                Route::post('/departamentos', [\App\Http\Controllers\NominaController::class, 'guardarDepartamento']);
                Route::put('/departamentos/{id}', [\App\Http\Controllers\NominaController::class, 'actualizarDepartamento']);
                Route::delete('/departamentos/{id}', [\App\Http\Controllers\NominaController::class, 'eliminarDepartamento']);
                Route::get('/frecuencias', [\App\Http\Controllers\NominaController::class, 'listarFrecuencias']);
                Route::post('/frecuencias', [\App\Http\Controllers\NominaController::class, 'guardarFrecuencia']);
                Route::put('/frecuencias/{id}', [\App\Http\Controllers\NominaController::class, 'actualizarFrecuencia']);
                Route::delete('/frecuencias/{id}', [\App\Http\Controllers\NominaController::class, 'eliminarFrecuencia']);

                Route::get('/empleados', [\App\Http\Controllers\NominaController::class, 'listarEmpleados']);
                Route::post('/empleados', [\App\Http\Controllers\NominaController::class, 'guardarEmpleado']);
                Route::put('/empleados/{id}', [\App\Http\Controllers\NominaController::class, 'actualizarEmpleado']);
                Route::post('/empleados/{id}/baja', [\App\Http\Controllers\NominaController::class, 'bajaEmpleado']);
                Route::post('/empleados/{id}/reingreso', [\App\Http\Controllers\NominaController::class, 'reingresoEmpleado']);
                Route::get('/empleados/{id}/contratos', [\App\Http\Controllers\NominaController::class, 'listarContratos']);
                Route::get('/empleados/{id}/historial-salarios', [\App\Http\Controllers\NominaController::class, 'historialSalarios']);
                Route::post('/empleados/{id}/historial-salarios', [\App\Http\Controllers\NominaController::class, 'guardarHistorialSalario']);
                Route::put('/historial-salarios/{id}', [\App\Http\Controllers\NominaController::class, 'actualizarHistorialSalario']);
                Route::delete('/historial-salarios/{id}', [\App\Http\Controllers\NominaController::class, 'eliminarHistorialSalario']);
                Route::get('/empleados/{id}/ficha-laboral/pdf', [\App\Http\Controllers\NominaReporteController::class, 'fichaLaboralPdf']);

                Route::get('/incidencias', [\App\Http\Controllers\NominaController::class, 'listarIncidencias']);
                Route::post('/incidencias', [\App\Http\Controllers\NominaController::class, 'guardarIncidencia']);
                Route::put('/incidencias/{id}', [\App\Http\Controllers\NominaController::class, 'actualizarIncidencia']);
                Route::delete('/incidencias/{id}', [\App\Http\Controllers\NominaController::class, 'eliminarIncidencia']);
                Route::get('/descuentos-recurrentes', [\App\Http\Controllers\NominaController::class, 'listarDescuentos']);
                Route::post('/descuentos-recurrentes', [\App\Http\Controllers\NominaController::class, 'guardarDescuento']);
                Route::put('/descuentos-recurrentes/{id}', [\App\Http\Controllers\NominaController::class, 'actualizarDescuento']);
                Route::delete('/descuentos-recurrentes/{id}', [\App\Http\Controllers\NominaController::class, 'eliminarDescuento']);

                Route::get('/patrono-igss', [\App\Http\Controllers\NominaController::class, 'listarPatronoIgss']);
                Route::post('/patrono-igss', [\App\Http\Controllers\NominaController::class, 'guardarPatronoIgss']);
                Route::put('/patrono-igss/{id}', [\App\Http\Controllers\NominaController::class, 'actualizarPatronoIgss']);
                Route::get('/conceptos-ingreso', [\App\Http\Controllers\NominaController::class, 'listarConceptosIngreso']);
                Route::post('/conceptos-ingreso', [\App\Http\Controllers\NominaController::class, 'guardarConceptoIngreso']);
                Route::put('/conceptos-ingreso/{id}', [\App\Http\Controllers\NominaController::class, 'actualizarConceptoIngreso']);
                Route::delete('/conceptos-ingreso/{id}', [\App\Http\Controllers\NominaController::class, 'eliminarConceptoIngreso']);
                Route::get('/excepciones', [\App\Http\Controllers\NominaController::class, 'listarExcepciones']);
                Route::post('/excepciones', [\App\Http\Controllers\NominaController::class, 'guardarExcepcion']);
                Route::put('/excepciones/{id}', [\App\Http\Controllers\NominaController::class, 'actualizarExcepcion']);
                Route::delete('/excepciones/{id}', [\App\Http\Controllers\NominaController::class, 'eliminarExcepcion']);
                Route::get('/planilla-grupos', [\App\Http\Controllers\NominaController::class, 'listarPlanillaGrupos']);
                Route::post('/planilla-grupos', [\App\Http\Controllers\NominaController::class, 'guardarPlanillaGrupo']);
                Route::put('/planilla-grupos/{id}', [\App\Http\Controllers\NominaController::class, 'actualizarPlanillaGrupo']);
                Route::delete('/planilla-grupos/{id}', [\App\Http\Controllers\NominaController::class, 'eliminarPlanillaGrupo']);
                Route::get('/prestamos-internos', [\App\Http\Controllers\NominaController::class, 'listarPrestamos']);
                Route::post('/prestamos-internos', [\App\Http\Controllers\NominaController::class, 'guardarPrestamo']);
                Route::get('/planilla-iva', [\App\Http\Controllers\NominaController::class, 'listarPlanillaIva']);
                Route::post('/planilla-iva', [\App\Http\Controllers\NominaController::class, 'guardarPlanillaIva']);

                Route::get('/param-contable', [\App\Http\Controllers\NominaController::class, 'listarParamContable']);
                Route::post('/param-contable', [\App\Http\Controllers\NominaController::class, 'guardarParamContable']);
                Route::put('/param-contable/{id}', [\App\Http\Controllers\NominaController::class, 'actualizarParamContable']);

                Route::prefix('parametrizacion')->group(function () {
                    Route::get('/resumen', [\App\Http\Controllers\NominaParametrizacionController::class, 'resumen']);
                    Route::get('/resolver', [\App\Http\Controllers\NominaParametrizacionController::class, 'resolver']);

                    Route::get('/igss-tasas', [\App\Http\Controllers\NominaParametrizacionController::class, 'listarTasasIgss']);
                    Route::post('/igss-tasas', [\App\Http\Controllers\NominaParametrizacionController::class, 'guardarTasaIgss']);
                    Route::put('/igss-tasas/{id}', [\App\Http\Controllers\NominaParametrizacionController::class, 'actualizarTasaIgss']);
                    Route::delete('/igss-tasas/{id}', [\App\Http\Controllers\NominaParametrizacionController::class, 'eliminarTasaIgss']);

                    Route::get('/igss-regimen-depto', [\App\Http\Controllers\NominaParametrizacionController::class, 'listarRegimenesIgssDepto']);
                    Route::post('/igss-regimen-depto', [\App\Http\Controllers\NominaParametrizacionController::class, 'guardarRegimenIgssDepto']);
                    Route::put('/igss-regimen-depto/{id}', [\App\Http\Controllers\NominaParametrizacionController::class, 'actualizarRegimenIgssDepto']);
                    Route::delete('/igss-regimen-depto/{id}', [\App\Http\Controllers\NominaParametrizacionController::class, 'eliminarRegimenIgssDepto']);

                    Route::get('/igss-complemento-cuentas', [\App\Http\Controllers\NominaParametrizacionController::class, 'listarCuentasComplementoIgss']);
                    Route::post('/igss-complemento-cuentas', [\App\Http\Controllers\NominaParametrizacionController::class, 'guardarCuentaComplementoIgss']);
                    Route::put('/igss-complemento-cuentas/{id}', [\App\Http\Controllers\NominaParametrizacionController::class, 'actualizarCuentaComplementoIgss']);
                    Route::delete('/igss-complemento-cuentas/{id}', [\App\Http\Controllers\NominaParametrizacionController::class, 'eliminarCuentaComplementoIgss']);

                    Route::get('/isr-parametros', [\App\Http\Controllers\NominaParametrizacionController::class, 'listarParametrosIsr']);
                    Route::post('/isr-parametros', [\App\Http\Controllers\NominaParametrizacionController::class, 'guardarParametroIsr']);
                    Route::put('/isr-parametros/{id}', [\App\Http\Controllers\NominaParametrizacionController::class, 'actualizarParametroIsr']);
                    Route::delete('/isr-parametros/{id}', [\App\Http\Controllers\NominaParametrizacionController::class, 'eliminarParametroIsr']);

                    Route::get('/actividades-costo', [\App\Http\Controllers\NominaParametrizacionController::class, 'listarActividadesCosto']);
                    Route::post('/actividades-costo', [\App\Http\Controllers\NominaParametrizacionController::class, 'guardarActividadCosto']);
                    Route::put('/actividades-costo/{id}', [\App\Http\Controllers\NominaParametrizacionController::class, 'actualizarActividadCosto']);
                    Route::delete('/actividades-costo/{id}', [\App\Http\Controllers\NominaParametrizacionController::class, 'eliminarActividadCosto']);

                    Route::get('/reparto-contable', [\App\Http\Controllers\NominaParametrizacionController::class, 'listarRepartoContable']);
                    Route::post('/reparto-contable', [\App\Http\Controllers\NominaParametrizacionController::class, 'guardarRepartoContable']);
                    Route::delete('/reparto-contable', [\App\Http\Controllers\NominaParametrizacionController::class, 'eliminarRepartoContable']);
                });

                Route::get('/periodos', [\App\Http\Controllers\NominaController::class, 'listarPeriodos']);
                Route::post('/periodos/procesar', [\App\Http\Controllers\NominaController::class, 'procesarPeriodo']);
                Route::get('/periodos/{id}', [\App\Http\Controllers\NominaController::class, 'verPeriodo']);
                Route::post('/periodos/{id}/cerrar', [\App\Http\Controllers\NominaController::class, 'cerrarPeriodo']);
                Route::post('/periodos/{id}/reabrir', [\App\Http\Controllers\NominaController::class, 'reabrirPeriodo']);
                Route::post('/planilla/calcular', [\App\Http\Controllers\NominaController::class, 'calcularPlanillaCompat']);

                Route::get('/prestaciones', [\App\Http\Controllers\NominaController::class, 'listarPrestaciones']);
                Route::post('/prestaciones', [\App\Http\Controllers\NominaController::class, 'registrarPrestacion']);

                // ========== FASE 4: OPERACIÓN DE NÓMINAS ==========
                Route::get('/calendario', [\App\Http\Controllers\NominaOperacionController::class, 'listarCalendario']);
                Route::post('/calendario', [\App\Http\Controllers\NominaOperacionController::class, 'guardarCalendario']);
                Route::post('/calendario/generar-anual', [\App\Http\Controllers\NominaOperacionController::class, 'generarCalendarioAnual']);
                Route::put('/calendario/{id}', [\App\Http\Controllers\NominaOperacionController::class, 'actualizarCalendario']);
                Route::delete('/calendario/{id}', [\App\Http\Controllers\NominaOperacionController::class, 'eliminarCalendario']);

                Route::get('/ingresos-variables', [\App\Http\Controllers\NominaOperacionController::class, 'listarIngresosVariables']);
                Route::post('/ingresos-variables', [\App\Http\Controllers\NominaOperacionController::class, 'guardarIngresoVariable']);
                Route::put('/ingresos-variables/{id}', [\App\Http\Controllers\NominaOperacionController::class, 'actualizarIngresoVariable']);
                Route::delete('/ingresos-variables/{id}', [\App\Http\Controllers\NominaOperacionController::class, 'eliminarIngresoVariable']);

                Route::get('/pagos', [\App\Http\Controllers\NominaOperacionController::class, 'listarPagos']);
                Route::post('/pagos/previsualizar', [\App\Http\Controllers\NominaOperacionController::class, 'previsualizarPagos']);
                Route::post('/pagos/aplicar', [\App\Http\Controllers\NominaOperacionController::class, 'aplicarPagos']);
                Route::get('/pagos/{id}', [\App\Http\Controllers\NominaOperacionController::class, 'verPago']);
                Route::post('/pagos/{id}/anular', [\App\Http\Controllers\NominaOperacionController::class, 'anularPago']);

                Route::get('/vacaciones', [\App\Http\Controllers\NominaOperacionController::class, 'listarVacaciones']);
                Route::post('/vacaciones', [\App\Http\Controllers\NominaOperacionController::class, 'registrarVacaciones']);
                Route::post('/vacaciones/{id}/anular', [\App\Http\Controllers\NominaOperacionController::class, 'anularVacaciones']);
                Route::get('/empleados/{id}/vacaciones-resumen', [\App\Http\Controllers\NominaOperacionController::class, 'resumenVacaciones']);

                Route::post('/finiquito/simular', [\App\Http\Controllers\NominaOperacionController::class, 'simularFiniquito']);
                Route::post('/finiquito/aplicar', [\App\Http\Controllers\NominaOperacionController::class, 'aplicarFiniquito']);

                Route::get('/prenomina', [\App\Http\Controllers\NominaOperacionController::class, 'prenomina']);
                Route::get('/pendientes-mes', [\App\Http\Controllers\NominaOperacionController::class, 'pendientesMes']);
                Route::post('/planilla-iva/encolar-ajuste-isr', [\App\Http\Controllers\NominaOperacionController::class, 'encolarAjusteIsr']);

                Route::get('/recibos-firmados', [\App\Http\Controllers\NominaOperacionController::class, 'listarRecibosFirmados']);
                Route::post('/recibos-firmados', [\App\Http\Controllers\NominaOperacionController::class, 'subirReciboFirmado']);
                Route::get('/recibos-firmados/{id}/descargar', [\App\Http\Controllers\NominaOperacionController::class, 'descargarReciboFirmado']);
                Route::delete('/recibos-firmados/{id}', [\App\Http\Controllers\NominaOperacionController::class, 'eliminarReciboFirmado']);

                // ========== FASE 5: PÓLIZAS DE NÓMINA Y CIERRE GUIADO ==========
                Route::get('/cierre-mensual/estado', [\App\Http\Controllers\NominaPolizaController::class, 'estadoCierre']);
                Route::post('/provisiones/registrar', [\App\Http\Controllers\NominaPolizaController::class, 'registrarProvisiones']);
                Route::get('/provisiones/resumen', [\App\Http\Controllers\NominaPolizaController::class, 'resumenProvisiones']);
                Route::get('/polizas', [\App\Http\Controllers\NominaPolizaController::class, 'listarPolizas']);
                Route::post('/polizas/generar', [\App\Http\Controllers\NominaPolizaController::class, 'generarPoliza']);
                Route::get('/polizas/{id}', [\App\Http\Controllers\NominaPolizaController::class, 'verPoliza']);
                Route::post('/polizas/{id}/contabilizar', [\App\Http\Controllers\NominaPolizaController::class, 'contabilizarPoliza']);
                Route::post('/polizas/{id}/anular', [\App\Http\Controllers\NominaPolizaController::class, 'anularPoliza']);

                Route::get('/recibos/{detalleId}/pdf', [\App\Http\Controllers\NominaReporteController::class, 'reciboPdf']);
                Route::get('/dashboard', [\App\Http\Controllers\NominaReporteController::class, 'dashboard']);
                Route::get('/pagos/{pagoId}/recibo/pdf', [\App\Http\Controllers\NominaReporteController::class, 'reciboPagoPdf']);
                Route::get('/reportes/planilla-prestacion/{tipo}/{anio}/{formato?}', [\App\Http\Controllers\NominaReporteController::class, 'planillaPrestacion'])->where('tipo', 'AGUINALDO|BONO14|aguinaldo|bono14')->where('formato', 'pdf|excel');
                Route::get('/reportes/libro-recibos/{anio}/{mes}/{formato?}', [\App\Http\Controllers\NominaReporteController::class, 'libroInternoRecibos'])->where('formato', 'pdf|excel');
                Route::get('/prestaciones/{prestacionId}/finiquito/pdf', [\App\Http\Controllers\NominaReporteController::class, 'finiquitoPdf']);
                Route::get('/empleados/{empleadoId}/constancia-isr/{anio}/pdf', [\App\Http\Controllers\NominaReporteController::class, 'constanciaIsrPdf']);
                Route::get('/reportes/planilla/{periodoId}/{formato?}', [\App\Http\Controllers\NominaReporteController::class, 'planilla'])->where('formato', 'pdf|excel');
                Route::get('/reportes/igss/{periodoId}/{formato?}', [\App\Http\Controllers\NominaReporteController::class, 'libroIgss'])->where('formato', 'txt|excel');
                Route::get('/reportes/mintrab/{anio}/{formato?}', [\App\Http\Controllers\NominaReporteController::class, 'libroMintrab'])->where('formato', 'pdf|excel');
                Route::get('/reportes/provisiones/{anio}/{formato?}', [\App\Http\Controllers\NominaReporteController::class, 'provisiones'])->where('formato', 'pdf|excel');
                Route::get('/reportes/archivo-bancario/{periodoId}/{formato?}', [\App\Http\Controllers\NominaReporteController::class, 'archivoBancario'])->where('formato', 'excel|txt');
            });

            // ========== FASE 6: ALIAS RETROCOMPATIBLES NOTIFICACIONES, METAS Y TICKETS INTERNOS ==========
            Route::middleware('auth:sanctum')->group(function () {
                Route::get('/notificaciones', [\App\Http\Controllers\Operativos\OperativosController::class, 'listarNotificaciones']);
                Route::post('/notificaciones/leer-todas', [\App\Http\Controllers\Operativos\OperativosController::class, 'marcarTodasNotificacionesLeidas']);
                Route::post('/notificaciones/eliminar-todas', [\App\Http\Controllers\Operativos\OperativosController::class, 'eliminarNotificacionesBandeja']);
                Route::post('/notificaciones/{id}/leer', [\App\Http\Controllers\Operativos\OperativosController::class, 'marcarNotificacionLeida']);
                Route::post('/notificaciones/{id}/eliminar', [\App\Http\Controllers\Operativos\OperativosController::class, 'eliminarNotificacion']);
                Route::middleware('modulo:metas')->group(function () {
                    Route::get('/metas-mensuales/usuarios', [\App\Http\Controllers\Operativos\OperativosController::class, 'listarUsuariosMetas']);
                    Route::get('/metas-mensuales', [\App\Http\Controllers\Operativos\OperativosController::class, 'listarMetas']);
                    Route::post('/metas-mensuales', [\App\Http\Controllers\Operativos\OperativosController::class, 'guardarMeta']);
                });
                Route::middleware('permiso:tickets')->group(function () {
                    Route::get('/tickets-internos', [\App\Http\Controllers\Operativos\OperativosController::class, 'listarTickets']);
                    Route::post('/tickets-internos', [\App\Http\Controllers\Operativos\OperativosController::class, 'crearTicket']);
                });
            });

            // ========== FASE 7: ALIAS RETROCOMPATIBLES CUMPLIMIENTO IVE / PLA AMPLIADO ==========
            Route::middleware(['auth:sanctum', 'modulo:cumplimiento'])->group(function () {
                Route::get('/cumplimiento-ampliado/rts', [\App\Http\Controllers\CumplimientoIveAmpliadoController::class, 'listarRts']);
                Route::post('/cumplimiento-ampliado/rts', [\App\Http\Controllers\CumplimientoIveAmpliadoController::class, 'crearRts']);
                Route::get('/cumplimiento-ampliado/estados-patrimoniales', [\App\Http\Controllers\CumplimientoIveAmpliadoController::class, 'listarEstadosPatrimoniales']);
                Route::post('/cumplimiento-ampliado/estados-patrimoniales', [\App\Http\Controllers\CumplimientoIveAmpliadoController::class, 'guardarEstadoPatrimonial']);
            });

            // ========== PARAMETRIZACIÓN DE CUENTAS ==========
            Route::prefix('parametrizacion-cuentas')->middleware('permiso:contabilidad')->group(function () {
                Route::get('/', [ParametrizacionCuentasController::class, 'index']);
                Route::get('/operacion/{tipo}', [ParametrizacionCuentasController::class, 'getPorOperacion']);
                Route::get('/tipos-operacion', [ParametrizacionCuentasController::class, 'getTiposOperacion']);
                Route::post('/', [ParametrizacionCuentasController::class, 'store']);
                Route::put('/{id}', [ParametrizacionCuentasController::class, 'update']);
                Route::delete('/{id}', [ParametrizacionCuentasController::class, 'destroy']);
                Route::post('/{id}/toggle', [ParametrizacionCuentasController::class, 'toggle']);
                Route::post('/batch', [ParametrizacionCuentasController::class, 'updateBatch']);
            });

            // ========== ASIENTOS CONTABLES ==========
            Route::prefix('asientos')->middleware(['permiso:contabilidad', 'periodo.abierto'])->group(function () {
                Route::get('/', [DiarioContableController::class, 'index']);
                Route::post('/', [DiarioContableController::class, 'store']);
                Route::get('/{id}', [DiarioContableController::class, 'show']);
                Route::get('/{id}/pdf', [DiarioContableController::class, 'descargarPdf']);
                Route::put('/{id}', [DiarioContableController::class, 'update']);
                Route::delete('/{id}', [DiarioContableController::class, 'destroy']);
                Route::post('/{id}/anular', [DiarioContableController::class, 'anular']);
                Route::post('/manual', [DiarioContableController::class, 'registrarManual']);
                Route::get('/estadisticas', [DiarioContableController::class, 'estadisticas']);
            });

            // ========== PARAMETRIZACIÓN DE MORA ==========
            Route::prefix('parametrizacion-mora')->middleware('permiso:contabilidad')->group(function () {
                Route::get('/', [\App\Http\Controllers\ParametrizacionMoraController::class, 'index']);
                Route::get('/activa', [\App\Http\Controllers\ParametrizacionMoraController::class, 'activa']);
                Route::post('/', [\App\Http\Controllers\ParametrizacionMoraController::class, 'store']);
                Route::put('/{id}', [\App\Http\Controllers\ParametrizacionMoraController::class, 'update']);
                Route::delete('/{id}', [\App\Http\Controllers\ParametrizacionMoraController::class, 'destroy']);
            });
        });

        // ========== CUMPLIMIENTO REGULATORIO (IVE) ==========
        Route::middleware(['auth:sanctum', 'modulo:cumplimiento'])->prefix('cumplimiento')->group(function () {
            Route::get('/resumen', [CumplimientoController::class, 'resumen']);
            Route::get('/configuracion', [CumplimientoController::class, 'configuracion']);
            Route::get('/reportes/rte', [CumplimientoController::class, 'reporteRTE']);
            Route::get('/reportes/alertas', [CumplimientoController::class, 'alertas']);
            Route::get('/reportes/kyc-clientes', [CumplimientoController::class, 'kycClientes']);
            Route::get('/reportes/consolidado-mensual', [CumplimientoController::class, 'consolidadoMensual']);
            Route::get('/exportar/{tipo}', [CumplimientoController::class, 'exportar']);

            // Fase 7: Cumplimiento IVE / PLA Ampliado
            Route::get('/empleados-directivos/{formato?}', [\App\Http\Controllers\CumplimientoIveAmpliadoController::class, 'empleadosDirectivos'])->where('formato', 'json|pdf|excel');
            Route::get('/estados-patrimoniales', [\App\Http\Controllers\CumplimientoIveAmpliadoController::class, 'listarEstadosPatrimoniales']);
            Route::post('/estados-patrimoniales', [\App\Http\Controllers\CumplimientoIveAmpliadoController::class, 'guardarEstadoPatrimonial']);
            Route::get('/estados-patrimoniales/{id}/pdf', [\App\Http\Controllers\CumplimientoIveAmpliadoController::class, 'estadoPatrimonialPdf']);
            Route::get('/pep-cpe/{formato?}', [\App\Http\Controllers\CumplimientoIveAmpliadoController::class, 'pepCpe'])->where('formato', 'json|pdf|excel');
            Route::get('/clientes/{id}/feic/pdf', [\App\Http\Controllers\CumplimientoIveAmpliadoController::class, 'feicClientePdf'])->whereNumber('id');
            Route::get('/rts-exportar/excel', [\App\Http\Controllers\CumplimientoIveAmpliadoController::class, 'exportarRtsExcel']);
            Route::get('/rts', [\App\Http\Controllers\CumplimientoIveAmpliadoController::class, 'listarRts']);
            Route::post('/rts', [\App\Http\Controllers\CumplimientoIveAmpliadoController::class, 'crearRts']);
            Route::get('/rts/{id}', [\App\Http\Controllers\CumplimientoIveAmpliadoController::class, 'verRts']);
            Route::post('/rts/{id}/evidencias', [\App\Http\Controllers\CumplimientoIveAmpliadoController::class, 'adjuntarEvidenciaRts']);
            Route::get('/rts/{id}/evidencias/{evidenciaId}/descargar', [\App\Http\Controllers\CumplimientoIveAmpliadoController::class, 'descargarEvidenciaRts']);
            Route::match(['patch', 'put'], '/rts/{id}/estado', [\App\Http\Controllers\CumplimientoIveAmpliadoController::class, 'cambiarEstadoRts']);
            Route::get('/rts/{id}/pdf', [\App\Http\Controllers\CumplimientoIveAmpliadoController::class, 'expedienteRtsPdf']);
            Route::get('/monitoreo-refinado/{formato?}', [\App\Http\Controllers\CumplimientoIveAmpliadoController::class, 'monitoreoRefinado'])->where('formato', 'json|pdf|excel');
        });

        // ========== MIGRACIONES (SOLO SUPERADMIN) ==========
        Route::middleware(['auth:sanctum', 'superadmin'])->prefix('migraciones')->group(function () {
             Route::get('/', [\App\Http\Controllers\MigracionController::class, 'index']);
             Route::get('/plantilla/{modelo}', [\App\Http\Controllers\MigracionController::class, 'downloadTemplate']);
             Route::post('/upload', [\App\Http\Controllers\MigracionController::class, 'upload']);
             Route::post('/execute', [\App\Http\Controllers\MigracionController::class, 'execute']);

             // Respaldo + limpieza (antes de rutas con {id})
             Route::post('/respaldo', [\App\Http\Controllers\MigracionController::class, 'crearRespaldo']);
             Route::get('/respaldos', [\App\Http\Controllers\MigracionController::class, 'listarRespaldos']);
             // Query ?filename=... (evitar .sql en el path: Apache/cPanel corta CORS en preflight)
             Route::get('/respaldos/descargar', [\App\Http\Controllers\MigracionController::class, 'descargarRespaldo']);
             Route::post('/limpiar-bd', [\App\Http\Controllers\MigracionController::class, 'limpiarBd']);

             Route::get('/{id}/cuadre', [\App\Http\Controllers\MigracionController::class, 'descargarCuadre']);
             Route::post('/{id}/revertir', [\App\Http\Controllers\MigracionController::class, 'revertir']);
        });
});



