<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EntregaProveedor;
use App\Models\PagoProveedor;
use App\Services\ConfiguracionEmpresaService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PagoProveedorController extends Controller
{
    public function __construct(private readonly ConfiguracionEmpresaService $configuracionEmpresaService)
    {
    }

    public function index(Request $request)
    {
        return response()->json($this->construirConsulta($request));
    }

    public function pdf(Request $request)
    {
        $pagos = $this->construirConsulta($request);
        $filtroFechaDesde = trim((string) $request->query('fecha_desde', ''));
        $filtroFechaHasta = trim((string) $request->query('fecha_hasta', ''));
        $filtroEstado = strtoupper(trim((string) $request->query('estado', '')));

        $html = view('pdf.pagos-proveedor', [
            'pagos' => $pagos,
            'fechaGeneracion' => now('America/Lima')->format('d/m/Y H:i:s'),
            'filtroFechaDesde' => $filtroFechaDesde,
            'filtroFechaHasta' => $filtroFechaHasta,
            'tituloReporte' => $filtroEstado === 'NO_PAGADO' ? 'Deuda pendiente de proveedores' : 'Historial de pago de proveedores',
            'totalGeneral' => (float) $pagos->sum($filtroEstado === 'NO_PAGADO' ? 'saldo' : 'total'),
            'etiquetaTotal' => $filtroEstado === 'NO_PAGADO' ? 'DEUDA TOTAL' : 'TOTAL GENERAL',
            'empresa' => $this->configuracionEmpresaService->obtener(),
            'logoEmpresa' => $this->configuracionEmpresaService->logoDataUri(),
        ])->render();

        return Pdf::loadHTML($html)
            ->setPaper('a4', 'landscape')
            ->download('historial-pagos-proveedor.pdf');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'usuario_id' => ['required', 'integer', 'exists:usuarios,usuario_id'],
            'entregas_ids' => ['required', 'array', 'min:1'],
            'entregas_ids.*' => ['integer', 'exists:entregas_proveedor,entrega_id'],
            'monto_transferencia' => ['required', 'numeric', 'min:0'],
            'monto_efectivo' => ['required', 'numeric', 'min:0'],
            'fecha_desde' => ['nullable', 'date'],
            'fecha_hasta' => ['nullable', 'date'],
        ]);

        return DB::transaction(function () use ($validated) {
            $entregas = EntregaProveedor::query()
                ->whereIn('entrega_id', $validated['entregas_ids'])
                ->when(Schema::hasColumn('entregas_proveedor', 'estado_pago'), function ($query) {
                    $query->where('estado_pago', 'PENDIENTE');
                })
                ->with('proveedor')
                ->lockForUpdate()
                ->get();

            if ($entregas->isEmpty()) {
                return response()->json(['message' => 'No hay entregas pendientes para pagar.'], 422);
            }

            $total = (float) $entregas->sum(fn (EntregaProveedor $entrega) => (float) $entrega->costo_total);
            $pagado = (float) $validated['monto_transferencia'] + (float) $validated['monto_efectivo'];
            $saldo = round($total - $pagado, 2);
            $estado = abs($saldo) < 0.0001 ? 'PAGADO' : 'PENDIENTE';

            if ($estado !== 'PAGADO' || $entregas->count() !== count(array_unique($validated['entregas_ids']))) {
                return response()->json(['message' => 'Revisa las entregas pendientes y el monto completo antes de pagar.'], 422);
            }

            $proveedores = $entregas
                ->map(fn (EntregaProveedor $entrega) => trim((string) ($entrega->proveedor?->nombres . ' ' . ($entrega->proveedor?->apellidos ?? ''))))
                ->filter(fn (string $nombre) => $nombre !== '')
                ->unique()
                ->values();

            $fechasEntregas = $entregas
                ->pluck('fecha_hora')
                ->filter()
                ->sort()
                ->values();

            $dataPago = [
                'usuario_id' => $validated['usuario_id'],
                'total' => $total,
                'monto_transferencia' => $validated['monto_transferencia'],
                'monto_efectivo' => $validated['monto_efectivo'],
                'saldo' => $saldo,
                'estado' => $estado,
                'fecha_desde' => $validated['fecha_desde'] ?? $fechasEntregas->first()?->toDateString(),
                'fecha_hasta' => $validated['fecha_hasta'] ?? $fechasEntregas->last()?->toDateString(),
                'cantidad_entregas' => $entregas->count(),
            ];

            if (Schema::hasColumn('pagos_proveedor', 'proveedor_id')) {
                $dataPago['proveedor_id'] = (int) $entregas->first()->proveedor_id;
            }

            if (Schema::hasColumn('pagos_proveedor', 'proveedor_pagado')) {
                $dataPago['proveedor_pagado'] = $proveedores->join(', ');
            }

            $pago = PagoProveedor::create($dataPago);
            if (Schema::hasTable('pagos_proveedor_detalles')) {
                $pendiente = round($pagado, 2);
                foreach ($entregas->sortBy('fecha_hora') as $entrega) {
                    $aplicado = min($pendiente, (float) $entrega->costo_total);
                    if ($aplicado <= 0) {
                        continue;
                    }
                    DB::table('pagos_proveedor_detalles')->insert([
                        'pago_id' => $pago->pago_id,
                        'entrega_id' => $entrega->entrega_id,
                        'monto_entrega' => $aplicado,
                        'estado_pago_anterior' => 'PENDIENTE',
                        'estado_pago_nuevo' => $estado,
                    ]);
                    $pendiente = round($pendiente - $aplicado, 2);
                }
            }

            if ($estado === 'PAGADO' && Schema::hasColumn('entregas_proveedor', 'estado_pago')) {
                EntregaProveedor::whereIn('entrega_id', $entregas->pluck('entrega_id'))->update(['estado_pago' => 'PAGADO']);
            }

            return response()->json($pago, 201);
        });
    }

    private function construirConsulta(Request $request): Collection
    {
        $search = mb_strtolower(trim((string) $request->query('search', '')));
        $fechaDesde = trim((string) $request->query('fecha_desde', ''));
        $fechaHasta = trim((string) $request->query('fecha_hasta', ''));
        $estado = strtoupper(trim((string) $request->query('estado', '')));

        $pagos = collect();
        if ($estado !== 'NO_PAGADO') {
            $query = PagoProveedor::query()
            ->when(Schema::hasColumn('pagos_proveedor', 'proveedor_id'), function ($builder) {
                $builder->with('proveedor');
            })
            ->orderByDesc('creado_en')
            ->orderByDesc('pago_id');

            if ($estado === 'PAGADO') {
                $query->where('estado', 'PAGADO');
            }

            if ($search !== '') {
                $query->where(function ($subquery) use ($search) {
                    $subquery
                        ->whereRaw('LOWER(estado) LIKE ?', ["%{$search}%"])
                        ->orWhereRaw('CAST(pago_id AS CHAR) LIKE ?', ["%{$search}%"])
                        ->when(Schema::hasColumn('pagos_proveedor', 'proveedor_pagado'), function ($builder) use ($search) {
                            $builder->orWhereRaw('LOWER(proveedor_pagado) LIKE ?', ["%{$search}%"]);
                        })
                        ->when(Schema::hasColumn('pagos_proveedor', 'proveedor_id'), function ($builder) use ($search) {
                            $builder->orWhereHas('proveedor', function ($proveedor) use ($search) {
                                $proveedor
                                    ->whereRaw('LOWER(nombres) LIKE ?', ["%{$search}%"])
                                    ->orWhereRaw('LOWER(COALESCE(apellidos, \'\')) LIKE ?', ["%{$search}%"])
                                    ->orWhereRaw('LOWER(COALESCE(nombre_empresa, \'\')) LIKE ?', ["%{$search}%"]);
                            });
                        });
                });
            }

            if ($fechaDesde !== '') {
                $query->whereDate('creado_en', '>=', $fechaDesde);
            }
            if ($fechaHasta !== '') {
                $query->whereDate('creado_en', '<=', $fechaHasta);
            }
            $pagos = $query->get();
        }

        $pendientes = collect();
        if ($estado !== 'PAGADO' && Schema::hasColumn('entregas_proveedor', 'estado_pago')) {
            $queryPendientes = EntregaProveedor::query()
                ->with('proveedor')
                ->where('estado_pago', 'PENDIENTE');

            if ($search !== '') {
                $queryPendientes->whereHas('proveedor', function ($proveedor) use ($search) {
                    $proveedor
                        ->whereRaw('LOWER(nombres) LIKE ?', ["%{$search}%"])
                        ->orWhereRaw('LOWER(COALESCE(apellidos, \'\')) LIKE ?', ["%{$search}%"])
                        ->orWhereRaw('LOWER(COALESCE(nombre_empresa, \'\')) LIKE ?', ["%{$search}%"]);
                });
            }
            if ($fechaDesde !== '') {
                $queryPendientes->whereDate('fecha_hora', '>=', $fechaDesde);
            }
            if ($fechaHasta !== '') {
                $queryPendientes->whereDate('fecha_hora', '<=', $fechaHasta);
            }

            $pendientes = $queryPendientes->get()->groupBy('proveedor_id')->map(function ($entregas, $proveedorId) {
                $primera = $entregas->first();
                $proveedor = $primera->proveedor;
                $nombrePersona = trim((string) (($proveedor?->nombres ?? '') . ' ' . ($proveedor?->apellidos ?? '')));
                $nombreEmpresa = trim((string) ($proveedor?->nombre_empresa ?? ''));
                $total = round((float) $entregas->sum('costo_total'), 2);
                $fechas = $entregas->pluck('fecha_hora')->filter()->sort()->values();

                return (object) [
                    'pago_id' => -((int) $proveedorId),
                    'proveedor_id' => (int) $proveedorId,
                    'proveedor' => $proveedor,
                    'proveedor_pagado' => $nombreEmpresa !== '' ? $nombreEmpresa : $nombrePersona,
                    'total' => $total,
                    'monto_transferencia' => 0,
                    'monto_efectivo' => 0,
                    'saldo' => $total,
                    'estado' => 'NO PAGADO',
                    'cantidad_entregas' => $entregas->count(),
                    'fecha_desde' => $fechas->first()?->toDateString(),
                    'fecha_hasta' => $fechas->last()?->toDateString(),
                    'creado_en' => $fechas->last()?->toDateTimeString(),
                    'detalle_entregas' => $entregas->sortBy('fecha_hora')->values()->map(function ($entrega) {
                        return (object) [
                            'fecha_hora' => $entrega->fecha_hora,
                            'tipo' => $entrega->tipo ?: '-',
                            'cantidad_pollos' => (int) $entrega->cantidad_pollos,
                            'peso_total_kg' => (float) $entrega->peso_total_kg,
                            'merma_kg' => (float) $entrega->merma_kg,
                            'costo_total' => (float) $entrega->costo_total,
                        ];
                    }),
                ];
            })->values();
        }

        return $pagos->concat($pendientes)->sortByDesc('creado_en')->values();
    }
}
