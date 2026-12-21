<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\VentasDiariasService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class OtrosProductosController extends Controller
{
    public function __construct(private readonly VentasDiariasService $ventasDiarias)
    {
    }
    public function stockDisponible()
    {
        return response()->json(
            DB::table('compras_lote_detalle as cld')
                ->join('compras_lote as cl', 'cl.compra_lote_id', '=', 'cld.compra_lote_id')
                ->where('cl.estado', 'ABIERTO')
                ->select('cld.producto_id', DB::raw('SUM(cld.cantidad) as cantidad'))
                ->groupBy('cld.producto_id')
                ->get()
        );
    }

    private const PRESENTACIONES_HUEVO = [
        'UNIDAD' => 1,
        'MEDIO_CASILLERO' => 15,
        'CASILLERO' => 30,
        'CUARTO_JAVA' => 90,
        'MEDIA_JAVA' => 180,
        'JAVA' => 360,
    ];

    public function clasificacionesHuevoIndex(Request $request)
    {
        $productoId = (int) $request->query('producto_id', 0);
        if ($productoId <= 0) {
            $productoId = (int) (DB::table('productos')
                ->where('grupo_venta', 'HUEVOS')
                ->where('nombre', 'Huevos')
                ->value('producto_id') ?? 0);
        }

        if ($productoId <= 0) {
            return response()->json([]);
        }

        $clasificaciones = DB::table('clasificaciones_huevo')
                ->where('producto_id', $productoId)
                ->where('activo', 1)
                ->orderBy('clasificacion_huevo_id')
                ->get([
                    'clasificacion_huevo_id as id',
                    'producto_id',
                    'codigo',
                    'nombre',
                ]);

        $clasificaciones->each(function ($clasificacion) {
            $precios = DB::table('clasificaciones_huevo_precios')
                ->where('clasificacion_huevo_id', $clasificacion->id)
                ->where('activo', 1)
                ->pluck('precio_venta', 'presentacion');
            $clasificacion->precios_presentacion = $precios;
            $clasificacion->precio_venta = $precios['UNIDAD'] ?? null;
        });

        return response()->json($clasificaciones);
    }

    public function lotesIndex(Request $request)
    {

        $lotes = DB::table('compras_lote as cl')
            ->join('compras_lote_detalle as cld', 'cl.compra_lote_id', '=', 'cld.compra_lote_id')
            ->join('productos as p', 'cld.producto_id', '=', 'p.producto_id')
            ->leftJoin('clasificaciones_huevo as ch', 'ch.clasificacion_huevo_id', '=', 'cld.clasificacion_huevo_id')
            ->leftJoin('proveedores as pr', 'cl.proveedor_id', '=', 'pr.proveedor_id')
            ->select([
                'cl.compra_lote_id',
                'cl.proveedor_id',
                'cl.codigo_comprobante',
                'cl.fecha_ingreso',
                'cl.creado_en',
                'cl.estado',
                'p.producto_id',
                'p.nombre as producto_nombre',
                'cld.clasificacion_huevo_id',
                'ch.nombre as clasificacion_huevo_nombre',
                'cld.cantidad',
                Schema::hasColumn('compras_lote_detalle', 'presentacion_ingreso') ? 'cld.presentacion_ingreso' : DB::raw('NULL as presentacion_ingreso'),
                Schema::hasColumn('compras_lote_detalle', 'cantidad_presentacion') ? 'cld.cantidad_presentacion' : DB::raw('NULL as cantidad_presentacion'),
                Schema::hasColumn('compras_lote_detalle', 'factor_conversion') ? 'cld.factor_conversion' : DB::raw('NULL as factor_conversion'),
                'cld.costo_kilo',
                Schema::hasColumn('compras_lote_detalle', 'costo_total_compra') ? 'cld.costo_total_compra' : DB::raw('NULL as costo_total_compra'),
                'cld.precio_venta',
                'pr.nombres as proveedor_nombres',
                'pr.apellidos as proveedor_apellidos',
                'pr.nombre_empresa as proveedor_nombre_empresa',
                'pr.ruc as proveedor_ruc',
                'pr.dni as proveedor_dni',
                DB::raw('ROW_NUMBER() OVER (PARTITION BY p.producto_id ORDER BY cl.compra_lote_id) as numero_lote'),
            ])
            ->orderByDesc('cl.compra_lote_id')
            ->get();

        return response()->json($lotes);
    }

    public function productosIndex(Request $request)
    {

        $termino = trim((string) $request->query('buscar', ''));
        $incluirInactivos = filter_var($request->query('incluir_inactivos', false), FILTER_VALIDATE_BOOLEAN);
        $stockAbierto = DB::table('compras_lote_detalle as cld')
            ->join('compras_lote as cl', 'cl.compra_lote_id', '=', 'cld.compra_lote_id')
            ->where('cl.estado', 'ABIERTO')
            ->groupBy('cld.producto_id')
            ->select('cld.producto_id', DB::raw('SUM(cld.cantidad) as stock_disponible'));

        $productos = DB::table('productos as p')
            ->leftJoinSub($stockAbierto, 'stock_abierto', function ($join) {
                $join->on('stock_abierto.producto_id', '=', 'p.producto_id');
            })
            ->select(
                'p.producto_id as id',
                'p.nombre',
                'p.grupo_venta',
                'p.precio_venta_kg',
                'p.activo',
                DB::raw('COALESCE(stock_abierto.stock_disponible, 0) as stock_disponible')
            )
            ->when(!$incluirInactivos, function ($query) {
                $query->where('p.activo', 1);
            })
            ->when($termino !== '', function ($query) use ($termino) {
                $query->where('p.nombre', 'like', '%' . $termino . '%');
            })
            ->when(
                $request->query('orden') === 'recientes',
                fn ($query) => $query->orderByDesc('p.producto_id'),
                fn ($query) => $query->orderBy('p.nombre')
            )
            ->get();

        return response()->json($productos);
    }

    public function productosStore(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'nombre' => ['required', 'string', 'max:80'],
            'grupo_venta' => ['required', 'in:POLLO_GALLINA,HUEVOS,CONGELADO,OTROS'],
            'precio_venta_kg' => ['nullable', 'numeric', 'min:0'],
            'activo' => ['nullable', 'boolean'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Datos inválidos', 'errors' => $validator->errors()], 422);
        }

        $nombre = mb_strtoupper(trim((string) $request->input('nombre')), 'UTF-8');
        $grupoVenta = strtoupper((string) $request->input('grupo_venta'));
        $precioVentaKg = $grupoVenta === 'CONGELADO' && $request->filled('precio_venta_kg')
            ? (float) $request->input('precio_venta_kg')
            : null;
        $activo = $request->has('activo') ? (int) $request->boolean('activo') : 1;
        $productoId = DB::table('productos')->insertGetId([
            'nombre' => $nombre,
            'grupo_venta' => $grupoVenta,
            'precio_venta_kg' => $precioVentaKg,
            'activo' => $activo,
        ]);

        return response()->json([
            'id' => $productoId,
            'nombre' => $nombre,
            'grupo_venta' => $grupoVenta,
            'precio_venta_kg' => $precioVentaKg,
            'activo' => $activo,
        ], 201);
    }

    public function productosUpdate(Request $request, int $productoId)
    {
        $validator = Validator::make($request->all(), [
            'nombre' => ['required', 'string', 'max:80'],
            'grupo_venta' => ['required', 'in:POLLO_GALLINA,HUEVOS,CONGELADO,OTROS'],
            'precio_venta_kg' => ['nullable', 'numeric', 'min:0'],
            'activo' => ['nullable', 'boolean'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Datos inválidos', 'errors' => $validator->errors()], 422);
        }

        $producto = DB::table('productos')->where('producto_id', $productoId)->first();
        if (!$producto) {
            return response()->json(['message' => 'Producto no encontrado'], 404);
        }

        $nombre = trim($request->input('nombre'));
        $grupoVenta = strtoupper((string) $request->input('grupo_venta'));
        $precioVentaKg = $grupoVenta === 'CONGELADO' && $request->filled('precio_venta_kg')
            ? (float) $request->input('precio_venta_kg')
            : null;
        $activo = $request->has('activo') ? (int) $request->boolean('activo') : (int) $producto->activo;

        DB::table('productos')
            ->where('producto_id', $productoId)
            ->update([
                'nombre' => $nombre,
                'grupo_venta' => $grupoVenta,
                'precio_venta_kg' => $precioVentaKg,
                'activo' => $activo,
            ]);

        return response()->json([
            'id' => $productoId,
            'nombre' => $nombre,
            'grupo_venta' => $grupoVenta,
            'precio_venta_kg' => $precioVentaKg,
            'activo' => $activo,
        ]);
    }

    public function productosDestroy(Request $request, int $productoId)
    {
        $producto = DB::table('productos')->where('producto_id', $productoId)->first();
        if (!$producto) {
            return response()->json(['message' => 'Producto no encontrado'], 404);
        }

        try {
            DB::table('productos')
                ->where('producto_id', $productoId)
                ->delete();
        } catch (QueryException $exception) {
            Log::warning('Producto no eliminado porque tiene registros relacionados.', [
                'producto_id' => $productoId,
                'exception' => $exception->getMessage(),
            ]);

            return response()->json([
                'message' => 'No se puede eliminar porque el producto tiene lotes o ventas asociados.',
            ], 409);
        }

        return response()->json([
            'id' => $productoId,
            'nombre' => $producto->nombre,
        ]);
    }

    public function lotesStore(Request $request)
    {

        $validator = Validator::make($request->all(), [
            'producto_id' => ['required', 'integer', 'exists:productos,producto_id'],
            'cantidad' => ['required', 'numeric', 'min:0.01'],
            'costo_kilo' => ['required', 'numeric', 'min:0'],
            'costo_total_compra' => ['nullable', 'numeric', 'min:0'],
            'precio_venta' => ['required', 'numeric', 'min:0'],
            'precios_presentacion' => ['nullable', 'array'],
            'precios_presentacion.*' => ['nullable', 'numeric', 'min:0'],
            'presentacion_ingreso' => ['nullable', 'string', 'max:30'],
            'cantidad_presentacion' => ['nullable', 'numeric', 'min:0.01'],
            'clasificacion_huevo_id' => ['nullable', 'integer', 'exists:clasificaciones_huevo,clasificacion_huevo_id'],
            'codigo_comprobante' => ['required', 'string', 'max:50'],
            'fecha_ingreso' => ['required', 'date'],
            'proveedor_id' => ['required', 'integer', 'exists:proveedores,proveedor_id'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Datos inválidos', 'errors' => $validator->errors()], 422);
        }

        $usuario = $request->user();
        if (!$usuario) {
            return response()->json(['message' => 'Usuario no autenticado'], 401);
        }

        $productoId = (int) $request->input('producto_id');
        $cantidad = (float) $request->input('cantidad');
        $costoKilo = (float) $request->input('costo_kilo');
        $costoTotalCompra = $request->filled('costo_total_compra') ? (float) $request->input('costo_total_compra') : null;
        $precioVenta = (float) $request->input('precio_venta');
        $preciosPresentacion = (array) $request->input('precios_presentacion', []);
        $codigoComprobante = trim((string) $request->input('codigo_comprobante'));
        $fecha = $request->input('fecha_ingreso');
        $proveedorId = (int) $request->input('proveedor_id');

        $producto = DB::table('productos')->where('producto_id', $productoId)->first();
        if (!$producto) {
            return response()->json(['message' => 'Producto no encontrado'], 404);
        }

        $esHuevo = ($producto->grupo_venta ?? '') === 'HUEVOS';
        try {
            $clasificacionHuevoId = $esHuevo
                ? $this->validarClasificacionHuevo($producto, $request->input('clasificacion_huevo_id'))
                : null;
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        if ($esHuevo) {
            foreach (array_keys(self::PRESENTACIONES_HUEVO) as $presentacion) {
                if (!array_key_exists($presentacion, $preciosPresentacion) || $preciosPresentacion[$presentacion] === null || $preciosPresentacion[$presentacion] === '') {
                    return response()->json(['message' => 'Completa el precio de cada presentación del huevo.'], 422);
                }
            }
            $precioVenta = (float) $preciosPresentacion['UNIDAD'];
        }
        $presentacionIngreso = $esHuevo ? strtoupper((string) $request->input('presentacion_ingreso', 'UNIDAD')) : null;
        $factorConversion = $esHuevo ? $this->factorPresentacionHuevo($presentacionIngreso) : null;
        if ($esHuevo && $factorConversion === null) {
            return response()->json(['message' => 'Presentacion de huevo no valida.'], 422);
        }
        $cantidadPresentacion = $esHuevo ? (float) $request->input('cantidad_presentacion', $cantidad) : null;
        if ($esHuevo) {
            $cantidad = round($cantidadPresentacion * $factorConversion, 2);
        }
        if ($costoTotalCompra === null) {
            $costoTotalCompra = round($cantidad * $costoKilo, 2);
        }

        $numeroLote = (int) DB::table('compras_lote_detalle')
            ->where('producto_id', $productoId)
            ->count() + 1;

        DB::beginTransaction();
        try {
            $precioMinimo = $this->precioMinimoSinPerdida($productoId, $cantidad, $costoTotalCompra, null, $clasificacionHuevoId);
            if ($precioVenta + 0.0001 < $precioMinimo) {
                throw new \DomainException('El precio de venta no puede ser menor a S/ ' . number_format($precioMinimo, 2) . ' para evitar pérdidas.');
            }

            $compraLoteId = DB::table('compras_lote')->insertGetId([
                'usuario_id' => $usuario->usuario_id,
                'proveedor_id' => $proveedorId,
                'codigo_comprobante' => $codigoComprobante,
                'fecha_ingreso' => $fecha,
                'estado' => 'ABIERTO',
                'creado_en' => now(),
            ]);

            $detalle = [
                'compra_lote_id' => $compraLoteId,
                'producto_id' => $productoId,
                'clasificacion_huevo_id' => $clasificacionHuevoId,
                'cantidad' => $cantidad,
                'costo_kilo' => $costoKilo,
                'precio_venta' => $precioVenta,
            ];

            if (Schema::hasColumn('compras_lote_detalle', 'presentacion_ingreso')) {
                $detalle['presentacion_ingreso'] = $presentacionIngreso;
            }
            if (Schema::hasColumn('compras_lote_detalle', 'cantidad_presentacion')) {
                $detalle['cantidad_presentacion'] = $cantidadPresentacion;
            }
            if (Schema::hasColumn('compras_lote_detalle', 'factor_conversion')) {
                $detalle['factor_conversion'] = $factorConversion;
            }
            if (Schema::hasColumn('compras_lote_detalle', 'costo_total_compra')) {
                $detalle['costo_total_compra'] = $costoTotalCompra;
            }

            DB::table('compras_lote_detalle')->insert($detalle);

            if ($esHuevo) {
                foreach ($preciosPresentacion as $presentacion => $precio) {
                    if (!array_key_exists($presentacion, self::PRESENTACIONES_HUEVO)) {
                        continue;
                    }
                    DB::table('clasificaciones_huevo_precios')->updateOrInsert(
                        [
                            'clasificacion_huevo_id' => $clasificacionHuevoId,
                            'presentacion' => $presentacion,
                        ],
                        [
                            'precio_venta' => (float) $precio,
                            'activo' => 1,
                            'updated_at' => now(),
                            'created_at' => now(),
                        ]
                    );
                }
            }

            if (($producto->grupo_venta ?? '') === 'CONGELADO') {
                DB::table('productos')
                    ->where('producto_id', $productoId)
                    ->update(['precio_venta_kg' => $precioVenta]);
            }

            DB::commit();
        } catch (\DomainException $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'No se pudo guardar el lote'], 500);
        }

        return response()->json([
            'numero_lote' => $numeroLote,
            'compra_lote_id' => $compraLoteId,
            'fecha_ingreso' => $fecha,
            'producto_id' => $productoId,
            'producto_nombre' => $producto->nombre,
            'clasificacion_huevo_id' => $clasificacionHuevoId,
            'cantidad' => $cantidad,
            'presentacion_ingreso' => $presentacionIngreso,
            'cantidad_presentacion' => $cantidadPresentacion,
            'factor_conversion' => $factorConversion,
            'costo_kilo' => $costoKilo,
            'costo_total_compra' => $costoTotalCompra,
            'precio_venta' => $precioVenta,
            'precios_presentacion' => $esHuevo ? $preciosPresentacion : [],
            'codigo_comprobante' => $codigoComprobante,
            'creado_en' => now()->toDateTimeString(),
            'estado' => 'ABIERTO',
            'proveedor_id' => $proveedorId,
        ], 201);
    }

    public function lotesUpdate(Request $request, int $compraLoteId)
    {

        $validator = Validator::make($request->all(), [
            'producto_id' => ['required', 'integer', 'exists:productos,producto_id'],
            'cantidad' => ['required', 'numeric', 'min:0.01'],
            'costo_kilo' => ['required', 'numeric', 'min:0'],
            'costo_total_compra' => ['nullable', 'numeric', 'min:0'],
            'precio_venta' => ['nullable', 'numeric', 'min:0'],
            'presentacion_ingreso' => ['nullable', 'string', 'max:30'],
            'cantidad_presentacion' => ['nullable', 'numeric', 'min:0.01'],
            'clasificacion_huevo_id' => ['nullable', 'integer', 'exists:clasificaciones_huevo,clasificacion_huevo_id'],
            'codigo_comprobante' => ['required', 'string', 'max:50'],
            'fecha_ingreso' => ['required', 'date'],
            'proveedor_id' => ['required', 'integer', 'exists:proveedores,proveedor_id'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Datos inválidos', 'errors' => $validator->errors()], 422);
        }

        $lote = DB::table('compras_lote')->where('compra_lote_id', $compraLoteId)->first();
        if (!$lote) {
            return response()->json(['message' => 'Lote no encontrado'], 404);
        }

        if ($lote->estado === 'CERRADO') {
            return response()->json(['message' => 'El lote está cerrado y no se puede editar'], 409);
        }

        $productoId = (int) $request->input('producto_id');
        $cantidad = (float) $request->input('cantidad');
        $costoKilo = (float) $request->input('costo_kilo');
        $costoTotalCompra = $request->filled('costo_total_compra') ? (float) $request->input('costo_total_compra') : null;
        $precioVenta = (float) $request->input('precio_venta');
        $codigoComprobante = trim((string) $request->input('codigo_comprobante'));
        $fecha = $request->input('fecha_ingreso');
        $proveedorId = (int) $request->input('proveedor_id');

        $producto = DB::table('productos')->where('producto_id', $productoId)->first();
        if (!$producto) {
            return response()->json(['message' => 'Producto no encontrado'], 404);
        }

        $esHuevo = ($producto->grupo_venta ?? '') === 'HUEVOS';
        try {
            $clasificacionHuevoId = $esHuevo
                ? $this->validarClasificacionHuevo($producto, $request->input('clasificacion_huevo_id'))
                : null;
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $presentacionIngreso = $esHuevo ? strtoupper((string) $request->input('presentacion_ingreso', 'UNIDAD')) : null;
        $factorConversion = $esHuevo ? $this->factorPresentacionHuevo($presentacionIngreso) : null;
        if ($esHuevo && $factorConversion === null) {
            return response()->json(['message' => 'Presentacion de huevo no valida.'], 422);
        }
        $cantidadPresentacion = $esHuevo ? (float) $request->input('cantidad_presentacion', $cantidad) : null;
        if ($esHuevo) {
            $cantidad = round($cantidadPresentacion * $factorConversion, 2);
        }
        if ($costoTotalCompra === null) {
            $costoTotalCompra = round($cantidad * $costoKilo, 2);
        }

        DB::beginTransaction();
        try {
            $precioMinimo = $this->precioMinimoSinPerdida($productoId, $cantidad, $costoTotalCompra, $compraLoteId, $clasificacionHuevoId);
            if ($precioVenta + 0.0001 < $precioMinimo) {
                throw new \DomainException('El precio de venta no puede ser menor a S/ ' . number_format($precioMinimo, 2) . ' para evitar pérdidas.');
            }

            DB::table('compras_lote')
                ->where('compra_lote_id', $compraLoteId)
                ->update([
                    'fecha_ingreso' => $fecha,
                    'codigo_comprobante' => $codigoComprobante,
                    'proveedor_id' => $proveedorId,
                ]);

            $detallePayload = [
                'producto_id' => $productoId,
                'clasificacion_huevo_id' => $clasificacionHuevoId,
                'cantidad' => $cantidad,
                'costo_kilo' => $costoKilo,
                'precio_venta' => $precioVenta,
            ];

            if (Schema::hasColumn('compras_lote_detalle', 'presentacion_ingreso')) {
                $detallePayload['presentacion_ingreso'] = $presentacionIngreso;
            }
            if (Schema::hasColumn('compras_lote_detalle', 'cantidad_presentacion')) {
                $detallePayload['cantidad_presentacion'] = $cantidadPresentacion;
            }
            if (Schema::hasColumn('compras_lote_detalle', 'factor_conversion')) {
                $detallePayload['factor_conversion'] = $factorConversion;
            }
            if (Schema::hasColumn('compras_lote_detalle', 'costo_total_compra')) {
                $detallePayload['costo_total_compra'] = $costoTotalCompra;
            }

            $detalleActualizado = DB::table('compras_lote_detalle')
                ->where('compra_lote_id', $compraLoteId)
                ->update($detallePayload);

            if ($detalleActualizado === 0) {
                DB::table('compras_lote_detalle')->insert([
                    'compra_lote_id' => $compraLoteId,
                    ...$detallePayload,
                ]);
            }

            if (($producto->grupo_venta ?? '') === 'CONGELADO') {
                DB::table('productos')
                    ->where('producto_id', $productoId)
                    ->update(['precio_venta_kg' => $precioVenta]);
            }

            if ($esHuevo) {
                foreach ((array) $request->input('precios_presentacion', []) as $presentacion => $precio) {
                    if (!array_key_exists($presentacion, self::PRESENTACIONES_HUEVO) || $precio === null || $precio === '') {
                        continue;
                    }
                    DB::table('clasificaciones_huevo_precios')->updateOrInsert(
                        [
                            'clasificacion_huevo_id' => $clasificacionHuevoId,
                            'presentacion' => $presentacion,
                        ],
                        [
                            'precio_venta' => (float) $precio,
                            'activo' => 1,
                            'updated_at' => now(),
                            'created_at' => now(),
                        ]
                    );
                }
            }

            DB::commit();
        } catch (\DomainException $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'No se pudo actualizar el lote'], 500);
        }

        $numeroLote = (int) DB::table('compras_lote_detalle')
            ->where('producto_id', $productoId)
            ->count();

        return response()->json([
            'numero_lote' => $numeroLote,
            'compra_lote_id' => $compraLoteId,
            'fecha_ingreso' => $fecha,
            'producto_id' => $productoId,
            'producto_nombre' => $producto->nombre,
            'clasificacion_huevo_id' => $clasificacionHuevoId,
            'cantidad' => $cantidad,
            'presentacion_ingreso' => $presentacionIngreso,
            'cantidad_presentacion' => $cantidadPresentacion,
            'factor_conversion' => $factorConversion,
            'costo_kilo' => $costoKilo,
            'costo_total_compra' => $costoTotalCompra,
            'precio_venta' => $precioVenta,
            'codigo_comprobante' => $codigoComprobante,
            'creado_en' => $lote->creado_en,
            'estado' => $lote->estado,
            'proveedor_id' => $proveedorId,
        ]);
    }

    public function lotesInhabilitar(Request $request, int $compraLoteId)
    {
        $lote = DB::table('compras_lote')->where('compra_lote_id', $compraLoteId)->first();
        if (!$lote) {
            return response()->json(['message' => 'Lote no encontrado'], 404);
        }

        if ($lote->estado === 'CERRADO') {
            return response()->json(['message' => 'El lote está cerrado y no se puede eliminar'], 409);
        }

        DB::table('compras_lote')
            ->where('compra_lote_id', $compraLoteId)
            ->update(['estado' => 'CERRADO']);

        return response()->json([
            'message' => 'Lote inhabilitado',
            'compra_lote_id' => $compraLoteId,
            'estado' => 'CERRADO',
        ]);
    }

    /**
     * Compatibilidad con clientes antiguos: nunca elimina físicamente el lote.
     */
    public function lotesDestroy(Request $request, int $compraLoteId)
    {
        return $this->lotesInhabilitar($request, $compraLoteId);
    }

    public function ventasDiariasEstado(Request $request)
    {

        $validator = Validator::make($request->all(), [
            'fecha' => ['required', 'date'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Fecha inválida', 'errors' => $validator->errors()], 422);
        }

        $usuario = $request->user();
        if (!$usuario) {
            return response()->json(['message' => 'No autenticado'], 401);
        }
        $esAdministrador = $usuario->role === 'admin';

        $fecha = $request->query('fecha');
        $tienePedidoId = Schema::hasColumn('otros_productos_ventas_diarias', 'pedido_id');
        $tieneOrigen = Schema::hasColumn('otros_productos_ventas_diarias', 'origen');

        $columnasBase = [
            'opvd.venta_op_diaria_id',
            'opvd.producto_id',
            'opvd.clasificacion_huevo_id',
            'opvd.compra_lote_detalle_id',
            'opvd.cantidad',
            Schema::hasColumn('otros_productos_ventas_diarias', 'presentacion_venta') ? 'opvd.presentacion_venta' : DB::raw('NULL as presentacion_venta'),
            Schema::hasColumn('otros_productos_ventas_diarias', 'cantidad_presentacion') ? 'opvd.cantidad_presentacion' : DB::raw('NULL as cantidad_presentacion'),
            Schema::hasColumn('otros_productos_ventas_diarias', 'factor_conversion') ? 'opvd.factor_conversion' : DB::raw('NULL as factor_conversion'),
            'opvd.precio',
            'opvd.total',
            'opvd.total_huevos',
            'opvd.total_congelados',
            'opvd.fecha_hora',
            'opvd.cerrado_en',
            'opvd.estado',
            'opvd.comprobante_venta_id',
            'opvd.motivo_anulacion',
            'p.nombre as producto_nombre',
            'p.grupo_venta',
            'ch.nombre as clasificacion_huevo_nombre',
            DB::raw("COALESCE(NULLIF(u.name, ''), NULLIF(u.usuario, ''), u.email, 'Usuario') as usuario_nombre"),
        ];

        $columnasConOrigen = [
            ...$columnasBase,
            $tienePedidoId ? 'opvd.pedido_id' : DB::raw('NULL as pedido_id'),
            $tieneOrigen ? 'opvd.origen' : DB::raw('NULL as origen'),
        ];

        $filasQuery = DB::table('otros_productos_ventas_diarias as opvd')
            ->join('productos as p', 'p.producto_id', '=', 'opvd.producto_id')
            ->leftJoin('clasificaciones_huevo as ch', 'ch.clasificacion_huevo_id', '=', 'opvd.clasificacion_huevo_id')
            ->leftJoin('users as u', 'u.id', '=', 'opvd.usuario_id')
            ->select($columnasConOrigen)
            ->whereDate('opvd.fecha_hora', $fecha);

        if (!$esAdministrador) {
            $filasQuery->where('opvd.usuario_id', $usuario->usuario_id);
        }

        if ($tienePedidoId && $tieneOrigen) {
            $filasQuery
                ->leftJoin('pedidos as pd', 'pd.pedido_id', '=', 'opvd.pedido_id')
                ->where(function ($query) {
                    $query
                        ->whereNull('opvd.pedido_id')
                        ->orWhereNull('opvd.origen')
                        ->orWhere('opvd.origen', '!=', 'PEDIDO_DELIVERY')
                        ->orWhereNull('pd.estado_id')
                        ->orWhereNotIn('pd.estado_id', [3, 5]);
                });
        }

        $filas = $filasQuery
            ->orderByDesc('opvd.venta_op_diaria_id')
            ->get();

        $cierresHistoricosQuery = DB::table('otros_productos_ventas_diarias as opvd')
            ->join('productos as p', 'p.producto_id', '=', 'opvd.producto_id')
            ->leftJoin('clasificaciones_huevo as ch', 'ch.clasificacion_huevo_id', '=', 'opvd.clasificacion_huevo_id')
            ->select([
                'opvd.venta_op_diaria_id',
                'opvd.producto_id',
                'opvd.clasificacion_huevo_id',
                'opvd.cantidad',
                Schema::hasColumn('otros_productos_ventas_diarias', 'presentacion_venta') ? 'opvd.presentacion_venta' : DB::raw('NULL as presentacion_venta'),
                Schema::hasColumn('otros_productos_ventas_diarias', 'cantidad_presentacion') ? 'opvd.cantidad_presentacion' : DB::raw('NULL as cantidad_presentacion'),
                Schema::hasColumn('otros_productos_ventas_diarias', 'factor_conversion') ? 'opvd.factor_conversion' : DB::raw('NULL as factor_conversion'),
                'opvd.precio',
                'opvd.total',
                'opvd.total_huevos',
                'opvd.total_congelados',
                'opvd.fecha_hora',
                'opvd.cerrado_en',
                'opvd.estado',
                'opvd.origen',
                'opvd.pedido_id',
                'opvd.comprobante_venta_id',
                'opvd.motivo_anulacion',
                'p.nombre as producto_nombre',
                'p.grupo_venta',
                'ch.nombre as clasificacion_huevo_nombre',
            ])
            ->whereNotNull('opvd.cerrado_en')
            ->whereNotNull('opvd.fecha_hora');

        if (!$esAdministrador) {
            $cierresHistoricosQuery->where('opvd.usuario_id', $usuario->usuario_id);
        }

        $cierresHistoricos = $cierresHistoricosQuery
            ->orderByDesc('opvd.cerrado_en')
            ->orderByDesc('opvd.venta_op_diaria_id')
            ->get()
            ->groupBy(function ($item) {
                $fechaHora = (string) ($item->fecha_hora ?? '');
                return strlen($fechaHora) >= 10 ? substr($fechaHora, 0, 10) : now()->toDateString();
            })
            ->map(function ($rows, $fechaCierre) {
                $totales = [
                    'huevos' => 0,
                    'congelados' => 0,
                ];

                $items = [];

                foreach ($rows as $row) {
                    $totalOriginal = (float) $row->total;
                    $subtotal = ($row->estado ?? 'ACTIVA') === 'ANULADA' ? 0 : $totalOriginal;

                    if ($row->grupo_venta === 'HUEVOS') {
                        $totales['huevos'] += $subtotal;
                    }

                    if ($row->grupo_venta === 'CONGELADO') {
                        $totales['congelados'] += $subtotal;
                    }

                    $items[] = [
                        'venta_op_diaria_id' => $row->venta_op_diaria_id,
                        'fecha_hora' => $row->fecha_hora,
                        'producto_id' => $row->producto_id,
                        'producto_nombre' => $row->producto_nombre,
                        'clasificacion_huevo_id' => $row->clasificacion_huevo_id,
                        'clasificacion_huevo_nombre' => $row->clasificacion_huevo_nombre,
                        'grupo_venta' => $row->grupo_venta,
                        'cantidad' => (float) $row->cantidad,
                        'presentacion_venta' => $row->presentacion_venta,
                        'cantidad_presentacion' => $row->cantidad_presentacion !== null ? (float) $row->cantidad_presentacion : null,
                        'factor_conversion' => $row->factor_conversion !== null ? (float) $row->factor_conversion : null,
                        'precio' => (float) $row->precio,
                        'total' => $totalOriginal,
                        'estado' => $row->estado ?? 'ACTIVA',
                        'origen' => $row->origen ?? 'MANUAL',
                        'pedido_id' => $row->pedido_id,
                        'comprobante_venta_id' => $row->comprobante_venta_id,
                        'motivo_anulacion' => $row->motivo_anulacion,
                    ];
                }

                return [
                    'fecha' => $fechaCierre,
                    'cerrado_en' => optional(collect($rows)->first())->cerrado_en,
                    'total_huevos' => $totales['huevos'],
                    'total_congelados' => $totales['congelados'],
                    'items' => $items,
                ];
            })
            ->values();

        return response()->json([
            'fecha' => $fecha,
            'cerrado' => $filas->contains(fn ($item) => !is_null($item->cerrado_en)),
            'filas' => $filas,
            'cierres' => $cierresHistoricos,
        ]);
    }

    public function ventasDiariasGuardar(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'fecha' => ['required', 'date'],
            'filas' => ['array'],
            'filas.*.venta_op_diaria_id' => ['nullable', 'integer'],
            'filas.*.client_key' => ['nullable', 'string', 'max:80'],
            'filas.*.producto_id' => ['required', 'integer', 'exists:productos,producto_id'],
            'filas.*.cantidad' => ['required', 'numeric', 'min:0.01'],
            'filas.*.precio' => ['required', 'numeric', 'min:0'],
            'filas.*.clasificacion_huevo_id' => ['nullable', 'integer', 'exists:clasificaciones_huevo,clasificacion_huevo_id'],
            'filas.*.presentacion_venta' => ['nullable', 'string', 'max:30'],
            'filas.*.cantidad_presentacion' => ['nullable', 'numeric', 'min:0.01'],
            'filas.*.fecha_hora' => ['nullable', 'date'],
            'filas.*.pedido_id' => ['nullable', 'integer', 'exists:pedidos,pedido_id'],
            'filas.*.origen' => ['nullable', 'in:MANUAL'],
            'eliminar_ids' => ['array'],
            'eliminar_ids.*' => ['integer'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Datos inválidos', 'errors' => $validator->errors()], 422);
        }

        $usuario = $request->user();
        if (!$usuario) {
            return response()->json(['message' => 'No autenticado'], 401);
        }

        $fecha = $request->input('fecha');
        $filas = collect($request->input('filas', []));
        $esAdministrador = $usuario->role === 'admin';
        if (!$esAdministrador && Carbon::parse($fecha)->toDateString() !== now('America/Lima')->toDateString()) {
            return response()->json(['message' => 'El vendedor solo puede registrar ventas del dia actual.'], 403);
        }
        $tienePedidoId = Schema::hasColumn('otros_productos_ventas_diarias', 'pedido_id');
        $tieneOrigen = Schema::hasColumn('otros_productos_ventas_diarias', 'origen');

        $productosVenta = DB::table('productos')
            ->whereIn('producto_id', $filas->pluck('producto_id')->filter()->values())
            ->get()
            ->keyBy('producto_id');

        $productoNoPermitido = $productosVenta->first(
            fn ($producto) => ! in_array($producto->grupo_venta, ['HUEVOS', 'CONGELADO'], true)
        );
        if ($productoNoPermitido) {
            return response()->json(['message' => 'Ventas diarias solo acepta productos de HUEVOS y CONGELADO.'], 422);
        }

        try {
            $filasNormalizadas = $filas->map(function ($fila) use ($productosVenta) {
                $producto = $productosVenta[(int) $fila['producto_id']] ?? null;
                return $this->normalizarFilaVentaDiaria($fila, $producto);
            });
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if (!$this->adquirirBloqueoVentasDiarias($fecha)) {
            return response()->json(['message' => 'El registro está siendo actualizado. Intenta nuevamente.'], 423);
        }

        try {
            $resultado = DB::transaction(function () use ($request, $fecha, $filasNormalizadas, $usuario, $esAdministrador, $tienePedidoId, $tieneOrigen) {
                $consultaCierre = DB::table('otros_productos_ventas_diarias')
                    ->whereDate('fecha_hora', $fecha)
                    ->whereNotNull('cerrado_en')
                    ->lockForUpdate();
                if (!$esAdministrador) {
                    $consultaCierre->where('usuario_id', $usuario->usuario_id);
                }
                if ($consultaCierre->exists()) {
                    throw new \DomainException('El día ya está cerrado. Reabre para editar.');
                }

                $idsEliminar = collect($request->input('eliminar_ids', []))->map(fn ($id) => (int) $id)->unique()->values();
                $idsActualizar = $filasNormalizadas->pluck('venta_op_diaria_id')->filter()->map(fn ($id) => (int) $id);
                $this->ventasDiarias->restaurarStockDeVentas($idsEliminar->merge($idsActualizar));
                if ($idsEliminar->isNotEmpty()) {
                    $eliminar = DB::table('otros_productos_ventas_diarias')
                        ->whereIn('venta_op_diaria_id', $idsEliminar)
                        ->where(function ($query) {
                            $query->whereNull('origen')->orWhere('origen', 'MANUAL');
                        })
                        ->whereNull('cerrado_en');
                    if (!$esAdministrador) {
                        $eliminar->where('usuario_id', $usuario->usuario_id);
                    }
                    $eliminar->delete();
                }

                $totales = $this->calcularTotalesPorFilas($filasNormalizadas);
                $guardadas = [];

                foreach ($filasNormalizadas as $fila) {
                    $ventaId = isset($fila['venta_op_diaria_id']) ? (int) $fila['venta_op_diaria_id'] : null;
                    $existente = null;
                    if ($ventaId) {
                        $consultaExistente = DB::table('otros_productos_ventas_diarias')
                            ->where('venta_op_diaria_id', $ventaId)
                            ->where(function ($query) {
                                $query->whereNull('origen')->orWhere('origen', 'MANUAL');
                            })
                            ->whereNull('cerrado_en')
                            ->lockForUpdate();
                        if (!$esAdministrador) {
                            $consultaExistente->where('usuario_id', $usuario->usuario_id);
                        }
                        $existente = $consultaExistente->first();
                        if (!$existente) {
                            throw new \DomainException('Una venta fue modificada o cerrada por otro usuario. Recarga la pantalla.');
                        }
                    }

                    $fechaHoraFila = !empty($fila['fecha_hora'])
                        ? Carbon::parse($fila['fecha_hora'])->format('Y-m-d H:i:s')
                        : Carbon::parse($fecha)->format('Y-m-d H:i:s');
                    if (Carbon::parse($fechaHoraFila)->toDateString() !== Carbon::parse($fecha)->toDateString()) {
                        throw new \InvalidArgumentException('La fecha de una fila no coincide con el día del registro.');
                    }

                    $origen = 'MANUAL';
                    $pedidoId = null;

                    $datosFila = [
                        'producto_id' => (int) $fila['producto_id'],
                        'clasificacion_huevo_id' => $fila['clasificacion_huevo_id'] ?? null,
                        'cantidad' => (float) $fila['cantidad'],
                        'precio' => (float) $fila['precio'],
                        'fecha_hora' => $fechaHoraFila,
                        'total' => (float) $fila['total'],
                        'total_huevos' => $totales['huevos'],
                        'total_congelados' => $totales['congelados'],
                        'estado' => 'ACTIVA',
                    ];
                    if ($tienePedidoId) {
                        $datosFila['pedido_id'] = $pedidoId ?: null;
                    }
                    if ($tieneOrigen) {
                        $datosFila['origen'] = $origen;
                    }
                    if (Schema::hasColumn('otros_productos_ventas_diarias', 'presentacion_venta')) {
                        $datosFila['presentacion_venta'] = $fila['presentacion_venta'] ?? null;
                    }
                    if (Schema::hasColumn('otros_productos_ventas_diarias', 'cantidad_presentacion')) {
                        $datosFila['cantidad_presentacion'] = $fila['cantidad_presentacion'] ?? null;
                    }
                    if (Schema::hasColumn('otros_productos_ventas_diarias', 'factor_conversion')) {
                        $datosFila['factor_conversion'] = $fila['factor_conversion'] ?? null;
                    }

                    if ($existente) {
                        DB::table('otros_productos_ventas_diarias')->where('venta_op_diaria_id', $ventaId)->update($datosFila);
                    } else {
                        $ventaId = DB::table('otros_productos_ventas_diarias')->insertGetId([
                            ...$datosFila,
                            'usuario_id' => $usuario->usuario_id,
                            'compra_lote_detalle_id' => null,
                            'cerrado_en' => null,
                            'creado_en' => now(),
                        ]);
                    }

                    $consumos = $this->ventasDiarias->reservarStockVenta(
                        $ventaId,
                        (int) $fila['producto_id'],
                        (float) $fila['cantidad'],
                        $fila['clasificacion_huevo_id'] ?? null
                    );
                    DB::table('otros_productos_ventas_diarias')
                        ->where('venta_op_diaria_id', $ventaId)
                        ->update(['compra_lote_detalle_id' => $consumos[0]['compra_lote_detalle_id'] ?? null]);

                    $guardadas[] = [
                        'client_key' => $fila['client_key'] ?? null,
                        'venta_op_diaria_id' => $ventaId,
                    ];
                }

                return $guardadas;
            });
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'No se pudo guardar el borrador'], 500);
        } finally {
            $this->liberarBloqueoVentasDiarias($fecha);
        }

        return response()->json(['message' => 'Borrador guardado', 'filas' => $resultado]);
    }

    public function ventasDiariasCerrar(Request $request)
    {

        $validator = Validator::make($request->all(), [
            'fecha' => ['required', 'date'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Fecha inválida', 'errors' => $validator->errors()], 422);
        }

        $usuario = $request->user();
        if (!$usuario) {
            return response()->json(['message' => 'No autenticado'], 401);
        }

        $fecha = $request->input('fecha');
        $esAdministrador = $usuario->role === 'admin';

        if (!$this->adquirirBloqueoVentasDiarias($fecha)) {
            return response()->json(['message' => 'El registro está siendo actualizado. Intenta nuevamente.'], 423);
        }

        try {

        $this->ventasDiarias->sincronizarFuentesDeFecha($fecha);

        $filasQuery = DB::table('otros_productos_ventas_diarias')
            ->whereDate('fecha_hora', $fecha)
            ->where('estado', 'ACTIVA')
            ->whereNull('cerrado_en')
            ->orderBy('venta_op_diaria_id');

        if (!$esAdministrador) {
            $filasQuery->where('usuario_id', $usuario->usuario_id);
        }

        $filas = $filasQuery->get();

        if ($filas->isEmpty()) {
            $consultaCerrado = DB::table('otros_productos_ventas_diarias')
                ->whereDate('fecha_hora', $fecha)
                ->where('estado', 'ACTIVA')
                ->whereNotNull('cerrado_en');

            if (!$esAdministrador) {
                $consultaCerrado->where('usuario_id', $usuario->usuario_id);
            }

            $yaCerrado = $consultaCerrado->exists();

            if ($yaCerrado) {
                return response()->json(['message' => 'El día ya está cerrado. Debes reabrir el día para editar.'], 409);
            }

            return response()->json(['message' => 'No hay filas para cerrar en esta fecha'], 422);
        }

        $ahora = Carbon::now('America/Lima')->format('Y-m-d H:i:s');

        DB::beginTransaction();
        try {
            foreach ($filas as $fila) {
                $consumos = $this->ventasDiarias->reservarStockVenta(
                    (int) $fila->venta_op_diaria_id,
                    (int) $fila->producto_id,
                    (float) $fila->cantidad,
                    $fila->clasificacion_huevo_id ?? null
                );
                $primerLoteId = $consumos[0]['compra_lote_detalle_id'] ?? null;
/*
                $detalleLote = DB::table('compras_lote_detalle as cld')
                    ->join('compras_lote as cl', 'cl.compra_lote_id', '=', 'cld.compra_lote_id')
                    ->where('cld.producto_id', $fila->producto_id)
                    ->where('cld.cantidad', '>=', $fila->cantidad)
                    ->where('cl.estado', 'ABIERTO')
                    ->orderBy('cl.fecha_ingreso')
                    ->orderBy('cld.compra_lote_detalle_id')
                    ->lockForUpdate()
                    ->first(['cld.compra_lote_detalle_id', 'cld.cantidad']);

                if (!$detalleLote) {
                    throw new \RuntimeException('Stock insuficiente para cerrar el día.');
                }

                DB::table('compras_lote_detalle')
                    ->where('compra_lote_detalle_id', $detalleLote->compra_lote_detalle_id)
                    ->update([
                        'cantidad' => (float) $detalleLote->cantidad - (float) $fila->cantidad,
                    ]);
*/

                DB::table('otros_productos_ventas_diarias')
                    ->where('venta_op_diaria_id', $fila->venta_op_diaria_id)
                    ->update([
                        'compra_lote_detalle_id' => $primerLoteId,
                        'cerrado_en' => $ahora,
                    ]);
            }

            DB::commit();
        } catch (\RuntimeException $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'No se pudo cerrar el día'], 500);
        }

        return response()->json(['message' => 'Día cerrado correctamente']);
        } finally {
            $this->liberarBloqueoVentasDiarias($fecha);
        }
    }

    public function ventasDiariasReabrir(Request $request)
    {

        $validator = Validator::make($request->all(), [
            'fecha' => ['required', 'date'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Fecha inválida', 'errors' => $validator->errors()], 422);
        }

        $usuario = $request->user();
        if (!$usuario) {
            return response()->json(['message' => 'No autenticado'], 401);
        }

        $fecha = $request->input('fecha');
        $esAdministrador = $usuario->role === 'admin';

        if (!$this->adquirirBloqueoVentasDiarias($fecha)) {
            return response()->json(['message' => 'El registro está siendo actualizado. Intenta nuevamente.'], 423);
        }

        try {

        $filasQuery = DB::table('otros_productos_ventas_diarias')
            ->whereDate('fecha_hora', $fecha)
            ->where('estado', 'ACTIVA')
            ->whereNotNull('cerrado_en');

        if (!$esAdministrador) {
            $filasQuery->where('usuario_id', $usuario->usuario_id);
        }

        $filas = $filasQuery->get();

        if ($filas->isEmpty()) {
            return response()->json(['message' => 'No hay cierre para reabrir en esta fecha'], 422);
        }

        DB::beginTransaction();
        try {
            $filasCerradas = DB::table('otros_productos_ventas_diarias')
                ->whereDate('fecha_hora', $fecha)
                ->where('estado', 'ACTIVA')
                ->whereNotNull('cerrado_en');

            if (!$esAdministrador) {
                $filasCerradas->where('usuario_id', $usuario->usuario_id);
            }

            $filasCerradas->update([
                'cerrado_en' => null,
            ]);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'No se pudo reabrir el día'], 500);
        }

        return response()->json(['message' => 'Día reabierto correctamente']);
        } finally {
            $this->liberarBloqueoVentasDiarias($fecha);
        }
    }

    private function consumirStockPorLotes(int $productoId, float $cantidadNecesaria, int $ventaId): array
    {
        $restante = round($cantidadNecesaria, 4);
        $consumos = [];

        DB::table('otros_productos_venta_lotes_consumos')
            ->where('venta_op_diaria_id', $ventaId)
            ->delete();

        $lotes = DB::table('compras_lote_detalle as cld')
            ->join('compras_lote as cl', 'cl.compra_lote_id', '=', 'cld.compra_lote_id')
            ->join('productos as p', 'p.producto_id', '=', 'cld.producto_id')
            ->where('cld.producto_id', $productoId)
            ->where('cld.cantidad', '>', 0)
            ->where('cl.estado', 'ABIERTO')
            ->orderBy('cl.fecha_ingreso')
            ->orderBy('cld.compra_lote_detalle_id')
            ->lockForUpdate()
            ->get([
                'cld.compra_lote_detalle_id',
                'cld.cantidad',
                'cld.costo_kilo',
                Schema::hasColumn('compras_lote_detalle', 'costo_total_compra') ? 'cld.costo_total_compra' : DB::raw('NULL as costo_total_compra'),
                Schema::hasColumn('compras_lote_detalle', 'cantidad_presentacion') ? 'cld.cantidad_presentacion' : DB::raw('NULL as cantidad_presentacion'),
                Schema::hasColumn('compras_lote_detalle', 'factor_conversion') ? 'cld.factor_conversion' : DB::raw('NULL as factor_conversion'),
                'p.grupo_venta',
            ]);

        foreach ($lotes as $lote) {
            if ($restante <= 0) {
                break;
            }

            $stockDisponible = (float) $lote->cantidad;
            $cantidadConsumida = min($restante, $stockDisponible);
            $costoUnitario = $this->costoUnitarioLote($lote);
            $costoTotal = round($cantidadConsumida * $costoUnitario, 2);

            DB::table('compras_lote_detalle')
                ->where('compra_lote_detalle_id', $lote->compra_lote_detalle_id)
                ->update([
                    'cantidad' => round($stockDisponible - $cantidadConsumida, 4),
                ]);

            DB::table('otros_productos_venta_lotes_consumos')->insert([
                'venta_op_diaria_id' => $ventaId,
                'compra_lote_detalle_id' => $lote->compra_lote_detalle_id,
                'cantidad' => $cantidadConsumida,
                'costo_unitario' => $costoUnitario,
                'costo_total' => $costoTotal,
                'creado_en' => now(),
            ]);

            $consumos[] = [
                'compra_lote_detalle_id' => $lote->compra_lote_detalle_id,
                'cantidad' => $cantidadConsumida,
                'costo_total' => $costoTotal,
            ];

            $restante = round($restante - $cantidadConsumida, 4);
        }

        if ($restante > 0.0001) {
            throw new \RuntimeException('Stock insuficiente para cerrar el dÃ­a.');
        }

        return $consumos;
    }

    private function restaurarStockPorConsumos($filas): void
    {
        $ventaIds = collect($filas)->pluck('venta_op_diaria_id')->filter()->values();
        $consumos = DB::table('otros_productos_venta_lotes_consumos')
            ->whereIn('venta_op_diaria_id', $ventaIds)
            ->whereNull('revertido_en')
            ->lockForUpdate()
            ->get();

        if ($consumos->isNotEmpty()) {
            $cantidadesPorDetalle = $consumos
                ->groupBy('compra_lote_detalle_id')
                ->map(fn ($filasConsumo) => (float) $filasConsumo->sum('cantidad'));
            $detalles = DB::table('compras_lote_detalle')
                ->whereIn('compra_lote_detalle_id', $cantidadesPorDetalle->keys())
                ->lockForUpdate()
                ->get()
                ->keyBy('compra_lote_detalle_id');

            foreach ($cantidadesPorDetalle as $detalleId => $cantidad) {
                $detalle = $detalles->get($detalleId);
                if (!$detalle) {
                    continue;
                }

                DB::table('compras_lote_detalle')
                    ->where('compra_lote_detalle_id', $detalleId)
                    ->update([
                        'cantidad' => round((float) $detalle->cantidad + $cantidad, 4),
                    ]);
            }

            DB::table('otros_productos_venta_lotes_consumos')
                ->whereIn('venta_op_diaria_id', $ventaIds)
                ->delete();

            return;
        }

        $cantidadesPorDetalle = collect($filas)
            ->filter(fn ($fila) => !empty($fila->compra_lote_detalle_id))
            ->groupBy('compra_lote_detalle_id')
            ->map(fn ($filasDetalle) => (float) $filasDetalle->sum('cantidad'));
        $detalles = DB::table('compras_lote_detalle')
            ->whereIn('compra_lote_detalle_id', $cantidadesPorDetalle->keys())
            ->lockForUpdate()
            ->get()
            ->keyBy('compra_lote_detalle_id');

        foreach ($cantidadesPorDetalle as $detalleId => $cantidad) {
            $detalle = $detalles->get($detalleId);
            if (!$detalle) {
                continue;
            }

            DB::table('compras_lote_detalle')
                ->where('compra_lote_detalle_id', $detalleId)
                ->update([
                    'cantidad' => round((float) $detalle->cantidad + $cantidad, 4),
                ]);
        }
    }

    private function precioMinimoSinPerdida(int $productoId, float $cantidadNueva, float $costoTotalNuevo, ?int $excluirCompraLoteId = null, ?int $clasificacionHuevoId = null): float
    {
        $consulta = DB::table('compras_lote_detalle as cld')
            ->join('compras_lote as cl', 'cl.compra_lote_id', '=', 'cld.compra_lote_id')
            ->join('productos as p', 'p.producto_id', '=', 'cld.producto_id')
            ->where('cld.producto_id', $productoId)
            ->where('cl.estado', 'ABIERTO')
            ->where('cld.cantidad', '>', 0)
            ->when($excluirCompraLoteId !== null, fn ($query) => $query->where('cld.compra_lote_id', '!=', $excluirCompraLoteId))
            ->when($clasificacionHuevoId !== null, fn ($query) => $query->where('cld.clasificacion_huevo_id', $clasificacionHuevoId))
            ->when($clasificacionHuevoId === null, fn ($query) => $query->whereNull('cld.clasificacion_huevo_id'))
            ->lockForUpdate();

        $lotesAnteriores = $consulta->get([
            'cld.cantidad',
            'cld.costo_kilo',
            Schema::hasColumn('compras_lote_detalle', 'costo_total_compra') ? 'cld.costo_total_compra' : DB::raw('NULL as costo_total_compra'),
            Schema::hasColumn('compras_lote_detalle', 'cantidad_presentacion') ? 'cld.cantidad_presentacion' : DB::raw('NULL as cantidad_presentacion'),
            Schema::hasColumn('compras_lote_detalle', 'factor_conversion') ? 'cld.factor_conversion' : DB::raw('NULL as factor_conversion'),
            'p.grupo_venta',
        ]);

        $cantidadAnterior = (float) $lotesAnteriores->sum('cantidad');
        $costoAnterior = (float) $lotesAnteriores->sum(
            fn ($lote) => (float) $lote->cantidad * $this->costoUnitarioLote($lote)
        );
        $cantidadTotal = $cantidadAnterior + $cantidadNueva;
        if ($cantidadTotal <= 0) {
            return 0;
        }

        return ceil((($costoAnterior + $costoTotalNuevo) / $cantidadTotal) * 100) / 100;
    }

    private function costoUnitarioLote(object $lote): float
    {
        if (($lote->grupo_venta ?? '') === 'HUEVOS') {
            $cantidadOriginal = (float) ($lote->cantidad_presentacion ?? 0) * (float) ($lote->factor_conversion ?? 0);
            $costoTotal = (float) ($lote->costo_total_compra ?? 0);

            if ($cantidadOriginal > 0 && $costoTotal > 0) {
                return round($costoTotal / $cantidadOriginal, 6);
            }
        }

        return round((float) ($lote->costo_kilo ?? 0), 6);
    }

    private function calcularTotalesPorFilas($filas): array
    {
        $productoIds = collect($filas)->pluck('producto_id')->filter()->values();
        if ($productoIds->isEmpty()) {
            return ['huevos' => 0, 'congelados' => 0];
        }

        $productos = DB::table('productos')
            ->whereIn('producto_id', $productoIds)
            ->pluck('grupo_venta', 'producto_id');

        $huevos = 0;
        $congelados = 0;

        foreach ($filas as $fila) {
            $productoId = (int) ($fila['producto_id'] ?? 0);
            $subtotal = isset($fila['total'])
                ? (float) $fila['total']
                : (float) ($fila['cantidad'] ?? 0) * (float) ($fila['precio'] ?? 0);
            $grupo = $productos[$productoId] ?? 'OTROS';

            if ($grupo === 'HUEVOS') {
                $huevos += $subtotal;
            }

            if ($grupo === 'CONGELADO') {
                $congelados += $subtotal;
            }
        }

        return [
            'huevos' => $huevos,
            'congelados' => $congelados,
        ];
    }

    private function normalizarFilaVentaDiaria($fila, ?object $producto): array
    {
        $productoId = (int) ($fila['producto_id'] ?? 0);
        $grupo = $producto?->grupo_venta ?? 'OTROS';
        $cantidad = (float) ($fila['cantidad'] ?? 0);
        $precio = (float) ($fila['precio'] ?? 0);
        if ($grupo === 'CONGELADO') {
            if ($producto?->precio_venta_kg === null) {
                throw new \InvalidArgumentException('Configura primero el precio fijo por kg de este congelado.');
            }
            $precio = (float) $producto->precio_venta_kg;
        }
        $clasificacionHuevoId = $grupo === 'HUEVOS'
            ? $this->clasificacionHuevoDeVentaDiaria($fila, $producto)
            : null;
        if ($grupo === 'HUEVOS' && $clasificacionHuevoId !== null) {
            $precioActual = $this->precioActualHuevo(
                $productoId,
                $clasificacionHuevoId,
                strtoupper((string) ($fila['presentacion_venta'] ?? 'UNIDAD'))
            );
            if ($precioActual !== null) {
                $precio = $precioActual;
            }
        }

        $normalizada = [
            ...$fila,
            'producto_id' => $productoId,
            'cantidad' => $cantidad,
            'precio' => $precio,
            'total' => round($cantidad * $precio, 2),
            'clasificacion_huevo_id' => $clasificacionHuevoId,
            'presentacion_venta' => null,
            'cantidad_presentacion' => null,
            'factor_conversion' => null,
        ];

        if ($grupo !== 'HUEVOS' || empty($fila['presentacion_venta'])) {
            return $normalizada;
        }

        $presentacion = strtoupper((string) ($fila['presentacion_venta'] ?? 'UNIDAD'));
        $factor = $this->factorPresentacionHuevo($presentacion);
        if ($factor === null) {
            throw new \InvalidArgumentException('Presentacion de huevo no valida.');
        }

        $cantidadPresentacion = (float) ($fila['cantidad_presentacion'] ?? $cantidad);
        $cantidadBase = round($cantidadPresentacion * $factor, 2);

        return [
            ...$normalizada,
            'cantidad' => $cantidadBase,
            'precio' => $precio,
            'total' => round($cantidadPresentacion * $precio, 2),
            'presentacion_venta' => $presentacion,
            'cantidad_presentacion' => $cantidadPresentacion,
            'factor_conversion' => $factor,
        ];
    }

    private function factorPresentacionHuevo(?string $presentacion): ?float
    {
        $clave = strtoupper((string) $presentacion);
        return isset(self::PRESENTACIONES_HUEVO[$clave]) ? (float) self::PRESENTACIONES_HUEVO[$clave] : null;
    }

    private function precioActualHuevo(int $productoId, int $clasificacionHuevoId, string $presentacion = 'UNIDAD'): ?float
    {
        $precio = DB::table('clasificaciones_huevo_precios')
            ->join('clasificaciones_huevo as ch', 'ch.clasificacion_huevo_id', '=', 'clasificaciones_huevo_precios.clasificacion_huevo_id')
            ->where('ch.producto_id', $productoId)
            ->where('clasificaciones_huevo_precios.clasificacion_huevo_id', $clasificacionHuevoId)
            ->where('clasificaciones_huevo_precios.presentacion', $presentacion)
            ->where('clasificaciones_huevo_precios.activo', 1)
            ->value('clasificaciones_huevo_precios.precio_venta');

        return $precio === null ? null : (float) $precio;
    }

    private function clasificacionHuevoDeVentaDiaria(array $fila, ?object $producto): ?int
    {
        if (! $producto || ($producto->grupo_venta ?? '') !== 'HUEVOS') {
            return null;
        }

        $ventaId = (int) ($fila['venta_op_diaria_id'] ?? 0);
        $esHistoricaSinClasificacion = $ventaId > 0
            && DB::table('otros_productos_ventas_diarias')
                ->where('venta_op_diaria_id', $ventaId)
                ->where('producto_id', (int) $producto->producto_id)
                ->whereNull('clasificacion_huevo_id')
                ->exists();

        return $this->validarClasificacionHuevo(
            $producto,
            $fila['clasificacion_huevo_id'] ?? null,
            ! $esHistoricaSinClasificacion
        );
    }

    private function validarClasificacionHuevo(object $producto, mixed $valor, bool $obligatoria = true): ?int
    {
        if (($producto->grupo_venta ?? '') !== 'HUEVOS') {
            return null;
        }

        $clasificacionId = (int) ($valor ?? 0);
        if ($clasificacionId <= 0) {
            if ($obligatoria) {
                throw new \InvalidArgumentException('Selecciona el tamaño del huevo: Pequeño, Mediano o Extra.');
            }

            return null;
        }

        $existe = DB::table('clasificaciones_huevo')
            ->where('clasificacion_huevo_id', $clasificacionId)
            ->where('producto_id', (int) $producto->producto_id)
            ->where('activo', 1)
            ->exists();

        if (! $existe) {
            throw new \InvalidArgumentException('La clasificación de huevo no corresponde al producto seleccionado.');
        }

        return $clasificacionId;
    }

    private function adquirirBloqueoVentasDiarias(string $fecha): bool
    {
        $clave = 'pollo-fresco:ventas-diarias:' . Carbon::parse($fecha)->toDateString();
        $resultado = DB::selectOne('SELECT GET_LOCK(?, 10) AS adquirido', [$clave]);
        return (int) ($resultado->adquirido ?? 0) === 1;
    }

    private function liberarBloqueoVentasDiarias(string $fecha): void
    {
        $clave = 'pollo-fresco:ventas-diarias:' . Carbon::parse($fecha)->toDateString();
        DB::selectOne('SELECT RELEASE_LOCK(?) AS liberado', [$clave]);
    }

}
