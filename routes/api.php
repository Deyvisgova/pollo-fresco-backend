<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ClienteController;
use App\Http\Controllers\Api\CmsPaginaPublicaController;
use App\Http\Controllers\Api\ComprobantePdfController;
use App\Http\Controllers\Api\ConfiguracionController;
use App\Http\Controllers\Api\ConfiguracionSunatController;
use App\Http\Controllers\Api\DocumentoIdentidadController;
use App\Http\Controllers\Api\EntregaProveedorController;
use App\Http\Controllers\Api\GastoController;
use App\Http\Controllers\Api\MantenimientoController;
use App\Http\Controllers\Api\OperacionSunatController;
use App\Http\Controllers\Api\OtrosProductosController;
use App\Http\Controllers\Api\PaginaPublicaController;
use App\Http\Controllers\Api\PagoProveedorController;
use App\Http\Controllers\Api\PedidoDeliveryController;
use App\Http\Controllers\Api\ProveedorController;
use App\Http\Controllers\Api\ReporteController;
use App\Http\Controllers\Api\UsuariosController;
use App\Http\Controllers\Api\VentaController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('/select-role', [AuthController::class, 'selectRole'])->middleware('throttle:10,1');
    Route::post('/email-code/verify', [AuthController::class, 'verifyEmailCode'])->middleware('throttle:5,1');
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');

    Route::middleware(['auth:sanctum', 'active'])->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/switch-role', [AuthController::class, 'switchRole'])->middleware('throttle:10,1');
        Route::put('/change-password', [AuthController::class, 'changePassword'])->middleware('throttle:5,1');
        Route::post('/logout', [AuthController::class, 'logout']);
    });
});

// El sitio publico solo expone contenido de lectura.
Route::get('pagina-publica', [PaginaPublicaController::class, 'mostrar']);
Route::get('pagina-publica/multimedia/{id}', [CmsPaginaPublicaController::class, 'verMultimedia'])->whereNumber('id');
Route::get('configuracion/empresa', [ConfiguracionController::class, 'mostrarEmpresa']);
Route::get('frontis/{archivo}', [PedidoDeliveryController::class, 'mostrarFotoFrontis'])
    ->middleware(['auth:sanctum', 'active'])
    ->where('archivo', '[A-Za-z0-9._-]+');
Route::get('documentos/{tipo}/{numero}', [DocumentoIdentidadController::class, 'mostrar'])
    ->middleware('throttle:30,1')
    ->whereIn('tipo', ['dni', 'ruc'])
    ->whereNumber('numero');
Route::get('mantenimiento/google-drive/callback', [MantenimientoController::class, 'callbackGoogleDrive']);

Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::get('/user', fn (Request $request) => $request->user());

    // El historial de pedidos solo lo consultan administrador y delivery.
    Route::middleware('role:admin,delivery')->group(function () {
        Route::get('pedidos-delivery', [PedidoDeliveryController::class, 'index']);
    });

    // Lecturas y registros operativos permitidos al vendedor.
    Route::middleware('role:admin,vendor')->group(function () {
        Route::get('proveedores', [ProveedorController::class, 'index']);
        Route::get('proveedores/{proveedor}', [ProveedorController::class, 'show']);
        Route::get('clientes', [ClienteController::class, 'index']);
        Route::post('clientes', [ClienteController::class, 'store']);
        Route::get('clientes/{cliente}', [ClienteController::class, 'show']);
        Route::get('entregas-proveedor', [EntregaProveedorController::class, 'index']);
        Route::post('entregas-proveedor', [EntregaProveedorController::class, 'store']);
        Route::get('entregas-proveedor-borradores', [EntregaProveedorController::class, 'borradores']);
        Route::put('entregas-proveedor-borrador', [EntregaProveedorController::class, 'guardarBorrador']);
        Route::delete('entregas-proveedor-borrador', [EntregaProveedorController::class, 'eliminarBorrador']);
        Route::delete('entregas-proveedor-borradores/{usuarioId}/{borradorId}/lineas/{lineaIndice}', [EntregaProveedorController::class, 'eliminarLineaBorrador']);
        Route::delete('entregas-proveedor-borradores/{usuarioId}/{borradorId}', [EntregaProveedorController::class, 'eliminarTarjetaBorrador']);
        Route::get('otros-productos/productos', [OtrosProductosController::class, 'productosIndex']);
        Route::get('otros-productos/clasificaciones-huevo', [OtrosProductosController::class, 'clasificacionesHuevoIndex']);
        Route::get('otros-productos/stock-disponible', [OtrosProductosController::class, 'stockDisponible']);
        Route::get('otros-productos/ventas-diarias', [OtrosProductosController::class, 'ventasDiariasEstado']);
        Route::put('otros-productos/ventas-diarias', [OtrosProductosController::class, 'ventasDiariasGuardar']);
        Route::get('ventas/preparar-desde-pedido/{pedido}', [VentaController::class, 'prepararDesdePedido']);
        Route::get('ventas/siguiente-correlativo', [VentaController::class, 'siguienteCorrelativo']);
        Route::post('ventas', [VentaController::class, 'store']);
        Route::get('ventas/{ventaId}/pdf', [ComprobantePdfController::class, 'descargar']);

        Route::post('pedidos-delivery', [PedidoDeliveryController::class, 'store']);
    });

    // Operaciones exclusivas del repartidor y del administrador.
    Route::middleware('role:admin,delivery')->group(function () {
        Route::get('pedidos-delivery/cobros-atrasados', [PedidoDeliveryController::class, 'cobrosAtrasadosDelivery']);
        Route::post('pedidos-delivery/cobros-atrasados/clientes/{cliente}/pagos', [PedidoDeliveryController::class, 'registrarCobroAtrasadoDelivery']);
        Route::post('pedidos-delivery/{pedido}/pagos', [PedidoDeliveryController::class, 'registrarPago']);
        Route::patch('pedidos-delivery/{pedido}/pagos/{pago}/vuelto-entregado', [PedidoDeliveryController::class, 'confirmarVueltoEntregado']);
        Route::patch('pedidos-delivery/{pedido}/gestion', [PedidoDeliveryController::class, 'gestionarEstadoPago']);
        Route::post('pedidos-delivery/{pedido}/ubicacion-evidencia', [PedidoDeliveryController::class, 'actualizarUbicacionEvidencia']);
        Route::patch('pedidos-delivery/{pedido}/ubicacion-evidencia', [PedidoDeliveryController::class, 'actualizarUbicacionEvidencia']);
    });

    Route::middleware('role:admin')->group(function () {
        Route::get('cuentas-por-cobrar', [PedidoDeliveryController::class, 'cuentasPorCobrar']);
        Route::get('cuentas-por-cobrar/clientes/{cliente}', [PedidoDeliveryController::class, 'cuentaPorCobrarCliente']);
        Route::post('cuentas-por-cobrar/clientes/{cliente}/pagos', [PedidoDeliveryController::class, 'registrarPagoCliente']);
        Route::apiResource('usuarios', UsuariosController::class);

        Route::get('mantenimiento', [MantenimientoController::class, 'index']);
        Route::get('mantenimiento/google-drive/autorizar', [MantenimientoController::class, 'autorizarGoogleDrive'])->middleware('throttle:10,1');
        Route::post('mantenimiento/google-drive/probar', [MantenimientoController::class, 'probarGoogleDrive'])->middleware('throttle:10,1');
        Route::post('mantenimiento/respaldos', [MantenimientoController::class, 'crearRespaldo'])->middleware('throttle:expensive');
        Route::get('mantenimiento/respaldos/{archivo}/descargar', [MantenimientoController::class, 'descargar']);
        Route::post('mantenimiento/respaldos/{archivo}/restaurar', [MantenimientoController::class, 'restaurar'])->middleware('throttle:3,1');
        Route::post('mantenimiento/restablecer-fabrica', [MantenimientoController::class, 'restablecerFabrica'])->middleware('throttle:3,1');

        Route::post('proveedores', [ProveedorController::class, 'store']);
        Route::put('proveedores/{proveedor}', [ProveedorController::class, 'update']);
        Route::patch('proveedores/{proveedor}', [ProveedorController::class, 'update']);
        Route::patch('proveedores/{proveedor}/estado', [ProveedorController::class, 'cambiarEstado']);
        Route::delete('proveedores/{proveedor}', [ProveedorController::class, 'destroy']);
        Route::put('clientes/{cliente}', [ClienteController::class, 'update']);
        Route::patch('clientes/{cliente}/estado', [ClienteController::class, 'actualizarEstado']);
        Route::patch('clientes/{cliente}', [ClienteController::class, 'update']);
        Route::put('entregas-proveedor/{entregaProveedor}', [EntregaProveedorController::class, 'update']);
        Route::delete('entregas-proveedor/{entregaProveedor}', [EntregaProveedorController::class, 'destroy']);
        Route::get('pagos-proveedor', [PagoProveedorController::class, 'index']);
        Route::get('pagos-proveedor/pdf', [PagoProveedorController::class, 'pdf']);
        Route::post('pagos-proveedor', [PagoProveedorController::class, 'store']);

        Route::get('gastos/resumen', [GastoController::class, 'resumen']);
        Route::get('gastos/categorias', [GastoController::class, 'categorias']);
        Route::post('gastos/categorias', [GastoController::class, 'guardarCategoria']);
        Route::post('gastos', [GastoController::class, 'guardarGasto']);
        Route::post('gastos/capital', [GastoController::class, 'guardarCapital']);
        Route::patch('gastos/capital/{capitalId}/anular', [GastoController::class, 'anularCapital']);
        Route::patch('gastos/{gastoId}/anular', [GastoController::class, 'eliminarGasto']);
        Route::delete('gastos/{gastoId}', [GastoController::class, 'eliminarGasto']);
        Route::put('gastos/venta-pollo-gallina', [GastoController::class, 'guardarVentaPolloGallina']);
        Route::post('gastos/cierre-mensual', [GastoController::class, 'cerrarMes']);
        Route::get('reportes/resumen', [ReporteController::class, 'resumen']);
        Route::get('reportes/pdf', [ReporteController::class, 'pdf']);
        Route::get('reportes/inicio', [ReporteController::class, 'inicio']);

        Route::post('otros-productos/productos', [OtrosProductosController::class, 'productosStore']);
        Route::put('otros-productos/productos/{productoId}', [OtrosProductosController::class, 'productosUpdate']);
        Route::delete('otros-productos/productos/{productoId}', [OtrosProductosController::class, 'productosDestroy']);
        Route::get('otros-productos/lotes', [OtrosProductosController::class, 'lotesIndex']);
        Route::post('otros-productos/lotes', [OtrosProductosController::class, 'lotesStore']);
        Route::put('otros-productos/lotes/{compraLoteId}', [OtrosProductosController::class, 'lotesUpdate']);
        Route::patch('otros-productos/lotes/{compraLoteId}/inhabilitar', [OtrosProductosController::class, 'lotesInhabilitar']);
        Route::delete('otros-productos/lotes/{compraLoteId}', [OtrosProductosController::class, 'lotesDestroy']);
        Route::post('otros-productos/ventas-diarias/cerrar', [OtrosProductosController::class, 'ventasDiariasCerrar']);
        Route::post('otros-productos/ventas-diarias/reabrir', [OtrosProductosController::class, 'ventasDiariasReabrir']);

        Route::post('configuracion/logo', [ConfiguracionController::class, 'subirLogo']);
        Route::delete('configuracion/logo', [ConfiguracionController::class, 'eliminarLogo']);
        Route::put('configuracion/empresa', [ConfiguracionController::class, 'guardarEmpresa']);
        Route::get('configuracion/sunat', [ConfiguracionSunatController::class, 'mostrar']);
        Route::put('configuracion/sunat', [ConfiguracionSunatController::class, 'guardar']);
        Route::post('configuracion/sunat/certificado', [ConfiguracionSunatController::class, 'subirCertificado']);
        Route::get('cms/pagina-publica', [CmsPaginaPublicaController::class, 'estado']);
        Route::put('cms/pagina-publica/borrador', [CmsPaginaPublicaController::class, 'guardarBorrador']);
        Route::post('cms/pagina-publica/publicar', [CmsPaginaPublicaController::class, 'publicar']);
        Route::post('cms/pagina-publica/versiones/{versionId}/restaurar', [CmsPaginaPublicaController::class, 'restaurar'])->whereNumber('versionId');
        Route::post('cms/multimedia', [CmsPaginaPublicaController::class, 'subirMultimedia'])->middleware('throttle:uploads');
        Route::delete('cms/multimedia/{id}', [CmsPaginaPublicaController::class, 'eliminarMultimedia'])->whereNumber('id');
        Route::post('cms/ofertas', [CmsPaginaPublicaController::class, 'guardarOferta']);
        Route::put('cms/ofertas/{id}', [CmsPaginaPublicaController::class, 'guardarOferta'])->whereNumber('id');
        Route::delete('cms/ofertas/{id}', [CmsPaginaPublicaController::class, 'eliminarOferta'])->whereNumber('id');
        Route::get('cms/catalogo-publico', [CmsPaginaPublicaController::class, 'listarProductosCatalogo']);
        Route::post('cms/catalogo-publico', [CmsPaginaPublicaController::class, 'guardarProductoCatalogo']);
        Route::put('cms/catalogo-publico/{id}', [CmsPaginaPublicaController::class, 'guardarProductoCatalogo'])->whereNumber('id');
        Route::delete('cms/catalogo-publico/{id}', [CmsPaginaPublicaController::class, 'eliminarProductoCatalogo'])->whereNumber('id');

        Route::get('ventas', [VentaController::class, 'index']);
        Route::post('ventas/{ventaId}/nota-credito', [VentaController::class, 'crearNotaCredito']);
        Route::post('ventas/{ventaId}/nota-debito', [VentaController::class, 'crearNotaDebito']);
        Route::post('ventas/{ventaId}/anular', [VentaController::class, 'anularInterno']);
        Route::post('ventas/{ventaId}/enviar-sunat', [VentaController::class, 'enviarSunat'])->middleware('throttle:sunat');
        Route::get('ventas/{ventaId}/xml', [VentaController::class, 'xml']);
        Route::get('ventas/{ventaId}/cdr', [VentaController::class, 'cdr']);
        Route::get('sunat/resumenes', [OperacionSunatController::class, 'resumenes']);
        Route::get('sunat/resumenes-pendientes', [OperacionSunatController::class, 'resumenesPendientes']);
        Route::post('sunat/resumenes', [OperacionSunatController::class, 'enviarResumen'])->middleware('throttle:sunat');
        Route::post('sunat/resumenes/{resumenId}/consultar', [OperacionSunatController::class, 'consultarResumen'])->middleware('throttle:sunat');
        Route::get('sunat/bajas', [OperacionSunatController::class, 'bajas']);
        Route::post('sunat/bajas/ventas/{ventaId}', [OperacionSunatController::class, 'enviarBaja'])->middleware('throttle:sunat');
        Route::post('sunat/bajas/{bajaId}/consultar', [OperacionSunatController::class, 'consultarBaja'])->middleware('throttle:sunat');
    });
});
