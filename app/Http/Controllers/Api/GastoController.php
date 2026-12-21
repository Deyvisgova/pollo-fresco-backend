<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\FondosService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class GastoController extends Controller
{
    private const FONDO_POLLO = 'POLLO_GALLINA';

    public function resumen(Request $request)
    {
        $request->validate([
            'fecha_desde' => 'required|date_format:Y-m-d',
            'fecha_hasta' => 'required|date_format:Y-m-d|after_or_equal:fecha_desde',
        ]);
        [$desde, $hasta] = $this->resolverRango($request);
        $hoy = Carbon::now('America/Lima')->toDateString();
        $corte = min($hoy, $hasta);
        $libro = (new FondosService)->cargar(min($desde, '2027-01-01', substr($corte, 0, 4).'-01-01'), $hasta);

        return response()->json($libro->resumen($desde, $hasta, $corte) + [
            'fecha_desde' => $desde,
            'fecha_hasta' => $hasta,
            'movimientos' => $this->movimientos($desde, $hasta, null),
            'auditoria' => $this->auditoria($desde, $hasta, null),
            'categorias' => $this->categoriasBase(),
            'cierres_mensuales' => $this->cierresMensuales(),
        ]);
    }

    public function categorias()
    {
        return response()->json($this->categoriasBase());
    }

    public function guardarCategoria(Request $request)
    {
        $validated = $request->validate([
            'nombre' => ['required', 'string', 'max:60'],
        ]);

        $nombre = trim($validated['nombre']);
        $antes = DB::table('gasto_categorias')->where('nombre', $nombre)->first();
        $id = DB::table('gasto_categorias')->updateOrInsert(
            ['nombre' => $nombre],
            ['nombre' => $nombre]
        );
        $categoria = DB::table('gasto_categorias')->where('nombre', $nombre)->first();

        $this->registrarAuditoria(
            $request,
            $antes ? 'CATEGORIA_EXISTENTE' : 'CATEGORIA_CREADA',
            'gasto_categorias',
            $categoria->categoria_id ?? null,
            null,
            'Categoria de gasto: '.$nombre,
            $antes,
            $categoria
        );

        return response()->json([
            'message' => 'Categoria guardada correctamente.',
            'categoria' => $categoria,
            'created' => $id,
        ], 201);
    }

    public function guardarGasto(Request $request)
    {
        return DB::transaction(function () use ($request) {
            DB::table('gasto_control')->where('id', 1)->lockForUpdate()->first();

            return $this->procesarGuardarGasto($request);
        }, 3);
    }

    private function procesarGuardarGasto(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'fondo' => ['required', Rule::in([self::FONDO_POLLO, 'HUEVOS', 'CONGELADO', 'GENERAL'])],
            'categoria_id' => ['nullable', 'integer', 'exists:gasto_categorias,categoria_id'],
            'categoria_nombre' => ['nullable', 'string', 'max:60'],
            'fecha' => ['required', 'date'],
            'descripcion' => ['required', 'string', 'max:200'],
            'monto' => ['required', 'numeric', 'min:0.01', 'max:99999999.99', 'decimal:0,2'],
            'nota' => ['nullable', 'string', 'max:250'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Datos invalidos', 'errors' => $validator->errors()], 422);
        }

        $validated = $validator->validated();
        $fechaGasto = Carbon::parse($validated['fecha'])->toDateString();
        if ($this->periodoEstaCerrado($fechaGasto)) {
            return response()->json(['message' => 'Este mes ya esta cerrado. No se pueden registrar gastos en ese periodo.'], 409);
        }

        $categoriaId = $validated['categoria_id'] ?? null;

        if (! $categoriaId && ! empty($validated['categoria_nombre'])) {
            $nombre = trim((string) $validated['categoria_nombre']);
            DB::table('gasto_categorias')->updateOrInsert(['nombre' => $nombre], ['nombre' => $nombre]);
            $categoriaId = DB::table('gasto_categorias')->where('nombre', $nombre)->value('categoria_id');
        }

        $gastoId = DB::table('gastos')->insertGetId([
            'usuario_id' => $request->user()->usuario_id,
            'categoria_id' => $categoriaId,
            'fondo' => $validated['fondo'],
            'fecha' => $fechaGasto,
            'descripcion' => trim($validated['descripcion']),
            'monto' => (float) $validated['monto'],
            'nota' => isset($validated['nota']) ? trim((string) $validated['nota']) : null,
            'estado' => 'ACTIVO',
            'creado_en' => now(),
        ]);

        $gasto = DB::table('gastos')->where('gasto_id', $gastoId)->first();
        $this->registrarAuditoria(
            $request,
            'GASTO_REGISTRADO',
            'gastos',
            $gastoId,
            $validated['fondo'],
            'Gasto por S/ '.$validated['monto'].' · '.trim($validated['descripcion']),
            null,
            $gasto
        );

        return response()->json([
            'message' => 'Gasto registrado correctamente.',
            'gasto' => $gasto,
        ], 201);
    }

    public function eliminarGasto(Request $request, int $gastoId)
    {
        return DB::transaction(function () use ($request, $gastoId) {
            DB::table('gasto_control')->where('id', 1)->lockForUpdate()->first();

            return $this->procesarEliminarGasto($request, $gastoId);
        }, 3);
    }

    private function procesarEliminarGasto(Request $request, int $gastoId)
    {
        $gasto = DB::table('gastos')->where('gasto_id', $gastoId)->first();

        if (! $gasto) {
            return response()->json(['message' => 'Gasto no encontrado.'], 404);
        }

        if (($gasto->estado ?? 'ACTIVO') === 'ANULADO') {
            return response()->json(['message' => 'Este gasto ya esta anulado.'], 409);
        }

        if ($this->periodoEstaCerrado($gasto->fecha)) {
            return response()->json(['message' => 'Este mes ya esta cerrado. No se pueden anular gastos de ese periodo.'], 409);
        }

        $motivo = trim((string) $request->input('motivo', 'Anulacion sin detalle'));
        DB::table('gastos')
            ->where('gasto_id', $gastoId)
            ->update([
                'estado' => 'ANULADO',
                'anulado_en' => now(),
                'anulado_por' => $request->user()->usuario_id,
                'motivo_anulacion' => $motivo,
            ]);

        $gastoAnulado = DB::table('gastos')->where('gasto_id', $gastoId)->first();
        $this->registrarAuditoria(
            $request,
            'GASTO_ANULADO',
            'gastos',
            $gastoId,
            $gasto->fondo ?? null,
            'Gasto anulado #'.$gastoId.' · '.mb_substr($motivo, 0, 200),
            $gasto,
            $gastoAnulado
        );

        return response()->json(['message' => 'Gasto anulado correctamente.']);
    }

    public function cuadre(Request $request)
    {
        $fecha = $request->validate(['fecha' => 'required|date_format:Y-m-d'])['fecha'];

        $dia = (new FondosService)->cargar($fecha, $fecha)->cuadre($fecha);
        $id = DB::table('gasto_cuadres')->where('fecha', $fecha)->value('id');
        $dia['historial'] = [];
        if ($id) {
            $dia['historial'] = DB::table('gasto_auditoria as a')
                ->leftJoin('usuarios as u', 'u.usuario_id', '=', 'a.usuario_id')
                ->where('a.entidad', 'gasto_cuadres')->where('a.entidad_id', $id)
                ->whereIn('a.accion', ['CUADRE_REGISTRADO', 'CUADRE_CORREGIDO'])
                ->select('a.accion', 'a.datos_antes', 'a.datos_despues', 'a.creado_en', 'u.nombres', 'u.apellidos', 'u.usuario')
                ->orderByDesc('a.auditoria_id')->limit(100)->get()->map(function ($a) {
                    $antes = json_decode($a->datos_antes ?? '{}', true);
                    $despues = json_decode($a->datos_despues ?? '{}', true);
                    $previo = (float) ($antes['mostrador'] ?? 0);
                    $actual = (float) ($despues['mostrador'] ?? 0);
                    $nombre = trim(($a->nombres ?? '').' '.($a->apellidos ?? ''));

                    return [
                        'accion' => $a->accion,
                        'importe' => round($actual - $previo, 2),
                        'acumulado' => $actual,
                        'fecha_hora' => $a->creado_en,
                        'usuario' => $nombre ?: ($a->usuario ?? 'Usuario'),
                        'nota' => $despues['nota'] ?? '',
                    ];
                })->all();
        }

        return response()->json($dia);
    }

    public function guardarCuadre(Request $request)
    {
        return DB::transaction(function () use ($request) {
            DB::table('gasto_control')->where('id', 1)->lockForUpdate()->first();

            return $this->procesarGuardarCuadre($request);
        }, 3);
    }

    private function procesarGuardarCuadre(Request $request)
    {
        $datos = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Carbon::now('America/Lima')->toDateString()],
            'total' => 'required_without:incremento|nullable|numeric|decimal:0,2|min:0|max:999999999.99',
            'incremento' => 'nullable|numeric|decimal:0,2|min:0.01|max:999999999.99',
            'conocido' => 'required|numeric',
            'version' => 'required|integer|min:0',
            'nota' => 'nullable|string|max:250',
        ]);
        $fecha = $datos['fecha'];
        if ($this->periodoEstaCerrado($fecha)) {
            return response()->json(['message' => 'El mes está cerrado.'], 409);
        }
        $antes = DB::table('gasto_cuadres')->where('fecha', $fecha)->lockForUpdate()->first();
        $dia = (new FondosService)->cargar($fecha, $fecha)->cuadre($fecha);
        $incremento = isset($datos['incremento']);
        if ((int) $datos['version'] !== $dia['version'] || (! $incremento && round($datos['conocido'] - $dia['conocido'], 2) != 0)) {
            return response()->json(['message' => 'Cambió el cuadre o los cobros. Actualiza el día antes de guardar.'], 409);
        }
        $mostrador = $incremento ? round($dia['mostrador'] + $datos['incremento'], 2) : round($datos['total'] - $dia['conocido'], 2);
        $total = round($mostrador + $dia['conocido'], 2);
        if ($mostrador < 0 || $total > 999999999.99 || ($antes && ! $incremento && ! trim($datos['nota'] ?? ''))) {
            return response()->json(['message' => 'Revisa el total e indica el motivo si corriges un cuadre.'], 422);
        }
        DB::table('gasto_cuadres')->updateOrInsert(['fecha' => $fecha], [
            'usuario_id' => $request->user()->usuario_id, 'total' => $total,
            'mostrador' => $mostrador, 'version' => $dia['version'] + 1,
            'nota' => $datos['nota'] ?? null, 'created_at' => $antes->created_at ?? now(), 'updated_at' => now(),
        ]);
        $nuevo = DB::table('gasto_cuadres')->where('fecha', $fecha)->first();
        $this->registrarAuditoria($request, $antes ? 'CUADRE_CORREGIDO' : 'CUADRE_REGISTRADO', 'gasto_cuadres',
            $nuevo->id, self::FONDO_POLLO, "Cuadre $fecha · S/ {$nuevo->total} ".($nuevo->nota ?? ''), $antes, $nuevo);

        return response()->json(['message' => 'Cuadre guardado.']);
    }

    public function cerrarMes(Request $request)
    {
        return DB::transaction(function () use ($request) {
            DB::table('gasto_control')->where('id', 1)->lockForUpdate()->first();

            return $this->procesarCerrarMes($request);
        }, 3);
    }

    private function procesarCerrarMes(Request $request)
    {
        $validated = $request->validate([
            'periodo' => ['required', 'date_format:Y-m'],
            'observacion' => ['nullable', 'string', 'max:250'],
        ]);

        $inicio = Carbon::createFromFormat('Y-m-d', $validated['periodo'].'-01');
        $desde = $inicio->copy()->startOfMonth()->toDateString();
        $hasta = $inicio->copy()->endOfMonth()->toDateString();
        if (DB::table('gasto_cierres_mensuales')->where('periodo', $validated['periodo'])->exists()) {
            return response()->json(['message' => 'Este mes ya fue cerrado.'], 409);
        }

        if ($hasta > Carbon::now('America/Lima')->toDateString()) {
            return response()->json(['message' => 'Espera al último día del mes para cerrar.'], 422);
        }
        $libro = (new FondosService)->cargar(min('2027-01-01', substr($desde, 0, 4).'-01-01'), $hasta);
        $resumen = $libro->resumen($desde, $hasta, $hasta);
        foreach ($resumen['diario'] as $fila) {
            if ($fila['diferencia'] != 0) {
                return response()->json(['message' => 'Revisa el cuadre del '.$fila['fecha'].'. Cambiaron los cobros.'], 409);
            }
        }
        $pollo = $resumen['fondos'][self::FONDO_POLLO];
        $otros = [];
        foreach (['ventas', 'costos', 'ganancia', 'gastos', 'saldo_periodo'] as $campo) {
            $otros[$campo] = round($resumen['fondos']['GENERAL'][$campo] - $pollo[$campo], 2);
        }

        $payload = [
            'usuario_id' => $request->user()->usuario_id,
            'periodo' => $validated['periodo'],
            'fecha_desde' => $desde,
            'fecha_hasta' => $hasta,
            'resumen_json' => json_encode($libro->cierre($desde, $hasta), JSON_THROW_ON_ERROR),
            'pollo_ventas' => $pollo['ventas'],
            'pollo_costos' => $pollo['costos'],
            'pollo_ganancia' => $pollo['ganancia'],
            'pollo_gastos' => $pollo['gastos'],
            'pollo_saldo' => $pollo['saldo_periodo'],
            'otros_ventas' => $otros['ventas'],
            'otros_costos' => $otros['costos'],
            'otros_ganancia' => $otros['ganancia'],
            'otros_gastos' => $otros['gastos'],
            'otros_saldo' => $otros['saldo_periodo'],
            'observacion' => isset($validated['observacion']) ? trim((string) $validated['observacion']) : null,
            'cerrado_en' => now(),
        ];

        $antes = null;
        DB::table('gasto_cierres_mensuales')->insert($payload);
        $cierre = DB::table('gasto_cierres_mensuales')->where('periodo', $validated['periodo'])->first();

        $this->registrarAuditoria(
            $request,
            $antes ? 'CIERRE_MENSUAL_ACTUALIZADO' : 'CIERRE_MENSUAL_REGISTRADO',
            'gasto_cierres_mensuales',
            $cierre->cierre_id ?? null,
            null,
            'Cierre mensual '.$validated['periodo'],
            $antes,
            $cierre
        );

        return response()->json([
            'message' => 'Mes cerrado correctamente.',
            'cierre' => $cierre,
        ]);
    }

    private function movimientos(string $desde, string $hasta, ?string $fondoFiltro): array
    {
        $gastos = DB::table('gastos as g')
            ->leftJoin('gasto_categorias as gc', 'gc.categoria_id', '=', 'g.categoria_id')
            ->select([
                'g.gasto_id as id',
                'g.fecha',
                'g.fondo',
                'g.descripcion as titulo',
                'g.monto',
                'g.nota',
                'g.estado',
                'g.motivo_anulacion',
                'gc.nombre as categoria',
            ])
            ->whereBetween('g.fecha', [$desde, $hasta])
            ->when($fondoFiltro, fn ($query) => $query->where('g.fondo', $fondoFiltro))
            ->orderByDesc('g.fecha')
            ->orderByDesc('g.gasto_id')

            ->get()
            ->map(function ($item) {
                return [
                    'id' => (int) $item->id,
                    'fecha' => $item->fecha,
                    'fondo' => $item->fondo,
                    'tipo' => 'GASTO',
                    'titulo' => $item->titulo,
                    'categoria' => $item->categoria ?? 'Sin categoria',
                    'monto' => (float) $item->monto,
                    'nota' => $item->nota,
                    'estado' => $item->estado ?? 'ACTIVO',
                    'motivo_anulacion' => $item->motivo_anulacion,
                ];
            })
            ->all();

        $compras = $this->movimientosCompras($desde, $hasta, $fondoFiltro);

        return collect([...$gastos, ...$compras])
            ->sortByDesc('fecha')

            ->values()
            ->all();
    }

    private function movimientosCompras(string $desde, string $hasta, ?string $fondoFiltro): array
    {
        $movimientos = [];

        if (! $fondoFiltro || $fondoFiltro === self::FONDO_POLLO) {
            $movimientos = array_merge($movimientos, DB::table('entregas_proveedor')
                ->select([
                    'entrega_id as id',
                    DB::raw('DATE(fecha_hora) as fecha'),
                    DB::raw("'".self::FONDO_POLLO."' as fondo"),
                    DB::raw("CONCAT('Compra ', COALESCE(tipo, 'pollo/gallina')) as titulo"),
                    'costo_total as monto',
                    DB::raw('NULL as nota'),
                    DB::raw("'ACTIVO' as estado"),
                    DB::raw('NULL as motivo_anulacion'),
                ])
                ->whereBetween(DB::raw('DATE(fecha_hora)'), [$desde, $hasta])
                ->where(function ($query) {
                    $query
                        ->whereRaw('UPPER(tipo) LIKE ?', ['%POLLO%'])
                        ->orWhereRaw('UPPER(tipo) LIKE ?', ['%GALLINA%']);
                })

                ->get()
                ->map(fn ($item) => $this->formatearMovimientoCompra($item))
                ->all());
        }

        if (Schema::hasTable('compras_lote') && Schema::hasTable('compras_lote_detalle')) {
            $usaCostoTotalCompra = Schema::hasColumn('compras_lote_detalle', 'costo_total_compra');
            $formula = $usaCostoTotalCompra
                ? 'COALESCE(cld.costo_total_compra, cld.costo_kilo * cld.cantidad)'
                : 'cld.costo_kilo * cld.cantidad';

            $movimientos = array_merge($movimientos, DB::table('compras_lote as cl')
                ->join('compras_lote_detalle as cld', 'cl.compra_lote_id', '=', 'cld.compra_lote_id')
                ->join('productos as p', 'p.producto_id', '=', 'cld.producto_id')
                ->select([
                    'cld.compra_lote_detalle_id as id',
                    'cl.fecha_ingreso as fecha',
                    'p.grupo_venta as fondo',
                    DB::raw("CONCAT('Compra ', p.nombre) as titulo"),
                    DB::raw("$formula as monto"),
                    'cl.codigo_comprobante as nota',
                    DB::raw("'ACTIVO' as estado"),
                    DB::raw('NULL as motivo_anulacion'),
                ])
                ->whereBetween('cl.fecha_ingreso', [$desde, $hasta])

                ->get()
                ->map(fn ($item) => $this->formatearMovimientoCompra($item))
                ->all());
        }

        return $movimientos;
    }

    private function formatearMovimientoCompra(object $item): array
    {
        return [
            'id' => (int) $item->id,
            'fecha' => $item->fecha,
            'fondo' => $item->fondo,
            'tipo' => 'COMPRA',
            'titulo' => $item->titulo,
            'categoria' => $item->fondo === self::FONDO_POLLO ? 'Reserva de proveedor' : 'Compra de lote',
            'monto' => (float) $item->monto,
            'nota' => $item->nota,
            'estado' => $item->estado ?? 'ACTIVO',
            'motivo_anulacion' => $item->motivo_anulacion,
        ];
    }

    private function auditoria(string $desde, string $hasta, ?string $fondoFiltro): array
    {
        return DB::table('gasto_auditoria as ga')
            ->leftJoin('usuarios as u', 'u.usuario_id', '=', 'ga.usuario_id')
            ->select([
                'ga.auditoria_id',
                'ga.accion',
                'ga.entidad',
                'ga.entidad_id',
                'ga.fondo',
                'ga.descripcion',
                'ga.creado_en',
                'u.nombres',
                'u.apellidos',
                'u.usuario',
            ])
            ->whereBetween(DB::raw('DATE(ga.creado_en)'), [$desde, $hasta])
            ->when($fondoFiltro, fn ($query) => $query->where('ga.fondo', $fondoFiltro))
            ->orderByDesc('ga.creado_en')
            ->orderByDesc('ga.auditoria_id')

            ->get()
            ->map(function ($item) {
                $nombre = trim((string) (($item->nombres ?? '').' '.($item->apellidos ?? '')));

                return [
                    'auditoria_id' => (int) $item->auditoria_id,
                    'accion' => $item->accion,
                    'entidad' => $item->entidad,
                    'entidad_id' => $item->entidad_id,
                    'fondo' => $item->fondo,
                    'descripcion' => $item->descripcion,
                    'creado_en' => $item->creado_en,
                    'usuario' => $nombre !== '' ? $nombre : ($item->usuario ?? 'Usuario'),
                ];
            })
            ->all();
    }

    private function cierresMensuales()
    {
        return DB::table('gasto_cierres_mensuales')
            ->orderByDesc('periodo')->get()->map(function ($c) {
                $datos = json_decode($c->resumen_json ?? '{}', true);
                $c->neta = $datos['fondos']['GENERAL']['ganancia'] ?? null;
                $c->reserva = $datos['reserva'] ?? null;
                unset($c->resumen_json);

                return $c;
            });
    }

    private function categoriasBase()
    {
        $base = ['Personal', 'Local', 'Servicios', 'Comida', 'Ropa', 'Transporte', 'Compras personales', 'Otros'];

        if (! DB::table('gasto_categorias')->exists()) {
            DB::table('gasto_categorias')->insertOrIgnore(array_map(fn ($nombre) => ['nombre' => $nombre], $base));
        }

        return DB::table('gasto_categorias')->orderBy('nombre')->get();
    }

    private function resolverRango(Request $request): array
    {
        $hoy = Carbon::now('America/Lima')->toDateString();
        $desde = $request->query('fecha_desde', $hoy);
        $hasta = $request->query('fecha_hasta', $desde);

        return [
            Carbon::parse($desde)->toDateString(),
            Carbon::parse($hasta)->toDateString(),
        ];
    }

    private function periodoEstaCerrado(string $fecha): bool
    {
        $periodo = Carbon::parse($fecha)->format('Y-m');

        return DB::table('gasto_cierres_mensuales')
            ->where('periodo', $periodo)
            ->exists();
    }

    private function registrarAuditoria(
        Request $request,
        string $accion,
        string $entidad,
        ?int $entidadId,
        ?string $fondo,
        string $descripcion,
        mixed $antes,
        mixed $despues
    ): void {
        DB::table('gasto_auditoria')->insert([
            'usuario_id' => $request->user()?->usuario_id,
            'accion' => $accion,
            'entidad' => $entidad,
            'entidad_id' => $entidadId,
            'fondo' => $fondo,
            'descripcion' => mb_substr($descripcion, 0, 250),
            'datos_antes' => $antes ? json_encode($antes, JSON_UNESCAPED_UNICODE) : null,
            'datos_despues' => $despues ? json_encode($despues, JSON_UNESCAPED_UNICODE) : null,
            'creado_en' => now(),
        ]);
    }
}
