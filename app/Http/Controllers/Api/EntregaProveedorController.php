<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EntregaProveedor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class EntregaProveedorController extends Controller
{
    public function borradores(Request $request)
    {
        $usuario = $request->user();
        $esAdministrador = $usuario?->role === 'admin';

        $query = DB::table('borradores_entrega_proveedor as b')
            ->join('usuarios as u', 'u.usuario_id', '=', 'b.usuario_id')
            ->select([
                'b.usuario_id',
                'b.contenido',
                'b.actualizado_en',
                'u.nombres',
                'u.apellidos',
            ])
            ->orderByDesc('b.actualizado_en');

        if (!$esAdministrador) {
            $query->where('b.usuario_id', $usuario->id);
        } else {
            $query->where('b.usuario_id', '<>', $usuario->id);
        }

        return response()->json(
            $query->get()->map(function ($borrador) {
                $tarjetas = json_decode($borrador->contenido, true) ?: [];
                $tarjetas = array_values(array_filter(
                    $tarjetas,
                    fn ($tarjeta) => !(bool) ($tarjeta['procesado'] ?? false)
                ));

                return [
                    'usuario_id' => (int) $borrador->usuario_id,
                    'usuario_nombre' => trim($borrador->nombres.' '.$borrador->apellidos),
                    'tarjetas' => $tarjetas,
                    'actualizado_en' => $borrador->actualizado_en,
                ];
            })->filter(fn ($borrador) => $borrador['tarjetas'] !== [])->values()
        );
    }

    public function guardarBorrador(Request $request)
    {
        $validated = $request->validate([
            'tarjetas' => ['present', 'array'],
        ]);

        $registroActual = DB::table('borradores_entrega_proveedor')
            ->where('usuario_id', $request->user()->id)
            ->first();
        $tarjetasActuales = $registroActual
            ? (json_decode($registroActual->contenido, true) ?: [])
            : [];
        $tarjetasPreservadas = array_values(array_filter(
            $tarjetasActuales,
            fn ($tarjeta) =>
                (bool) ($tarjeta['enviado'] ?? false) ||
                (bool) ($tarjeta['procesado'] ?? false)
        ));
        $tarjetasEntrantes = $validated['tarjetas'];
        $idsProcesados = array_values(array_filter(array_map(
            fn ($tarjeta) =>
                (bool) ($tarjeta['procesado'] ?? false)
                    ? ($tarjeta['borradorId'] ?? null)
                    : null,
            $tarjetasActuales
        )));
        $tarjetasEntrantes = array_values(array_filter(
            $tarjetasEntrantes,
            fn ($tarjeta) =>
                !in_array($tarjeta['borradorId'] ?? null, $idsProcesados, true)
        ));
        $idsEntrantes = array_filter(array_column($tarjetasEntrantes, 'borradorId'));
        $tarjetasPreservadas = array_values(array_filter(
            $tarjetasPreservadas,
            fn ($tarjeta) =>
                (bool) ($tarjeta['procesado'] ?? false) ||
                !in_array($tarjeta['borradorId'] ?? null, $idsEntrantes, true)
        ));

        DB::table('borradores_entrega_proveedor')->updateOrInsert(
            ['usuario_id' => $request->user()->id],
            [
                'contenido' => json_encode(
                    [...$tarjetasPreservadas, ...$tarjetasEntrantes],
                    JSON_UNESCAPED_UNICODE
                ),
                'actualizado_en' => now('America/Lima')->toDateTimeString(),
            ]
        );

        return response()->json(['message' => 'Borrador sincronizado']);
    }

    public function eliminarBorrador(Request $request)
    {
        DB::table('borradores_entrega_proveedor')
            ->where('usuario_id', $request->user()->id)
            ->delete();

        return response()->json(['message' => 'Borrador eliminado']);
    }

    public function eliminarTarjetaBorrador(Request $request, int $usuarioId, string $borradorId)
    {
        if ($request->user()?->role !== 'admin') {
            return response()->json(['message' => 'No autorizado'], 403);
        }

        $registro = DB::table('borradores_entrega_proveedor')
            ->where('usuario_id', $usuarioId)
            ->first();
        if (!$registro) {
            return response()->json(['message' => 'Borrador no encontrado'], 404);
        }

        $tarjetas = json_decode($registro->contenido, true) ?: [];
        $tarjetas = array_map(function ($tarjeta) use ($borradorId) {
            if ((string) ($tarjeta['borradorId'] ?? '') === $borradorId) {
                $tarjeta['procesado'] = true;
                $tarjeta['enviado'] = true;
            }

            return $tarjeta;
        }, $tarjetas);

        DB::table('borradores_entrega_proveedor')
            ->where('usuario_id', $usuarioId)
            ->update([
                'contenido' => json_encode($tarjetas, JSON_UNESCAPED_UNICODE),
                'actualizado_en' => now('America/Lima')->toDateTimeString(),
            ]);

        return response()->json(['message' => 'Registro en curso finalizado']);
    }

    public function eliminarLineaBorrador(
        Request $request,
        int $usuarioId,
        string $borradorId,
        int $lineaIndice
    ) {
        if ($request->user()?->role !== 'admin') {
            return response()->json(['message' => 'No autorizado'], 403);
        }

        $registro = DB::table('borradores_entrega_proveedor')
            ->where('usuario_id', $usuarioId)
            ->first();
        if (!$registro) {
            return response()->json(['message' => 'Borrador no encontrado'], 404);
        }

        $tarjetas = json_decode($registro->contenido, true) ?: [];
        $encontrada = false;
        foreach ($tarjetas as &$tarjeta) {
            if ((string) ($tarjeta['borradorId'] ?? '') !== $borradorId) {
                continue;
            }

            $lineas = array_values($tarjeta['lineas'] ?? []);
            if (!array_key_exists($lineaIndice, $lineas)) {
                break;
            }

            array_splice($lineas, $lineaIndice, 1);
            $tarjeta['lineas'] = array_values($lineas);
            if ($tarjeta['lineas'] === []) {
                $tarjeta['procesado'] = true;
                $tarjeta['enviado'] = true;
            }
            $encontrada = true;
            break;
        }
        unset($tarjeta);

        if (!$encontrada) {
            return response()->json(['message' => 'Fila no encontrada'], 404);
        }

        DB::table('borradores_entrega_proveedor')
            ->where('usuario_id', $usuarioId)
            ->update([
                'contenido' => json_encode($tarjetas, JSON_UNESCAPED_UNICODE),
                'actualizado_en' => now('America/Lima')->toDateTimeString(),
            ]);

        return response()->json(['message' => 'Fila eliminada del borrador']);
    }

    /**
     * Listar entregas de proveedores.
     */
    public function index(Request $request)
    {
        $proveedorId = $request->query('proveedor_id');
        $fechaHora = $request->query('fecha_hora');
        $fechaDesde = $request->query('fecha_desde');
        $fechaHasta = $request->query('fecha_hasta');

        $query = EntregaProveedor::with('proveedor')
            ->orderByDesc('fecha_hora')
            ->orderByDesc('entrega_id');

        if ($proveedorId) {
            $query->where('proveedor_id', $proveedorId);
        }

        if ($fechaHora) {
            $query->whereDate('fecha_hora', $fechaHora);
        }

        if ($fechaDesde) {
            $query->whereDate('fecha_hora', '>=', $fechaDesde);
        }

        if ($fechaHasta) {
            $query->whereDate('fecha_hora', '<=', $fechaHasta);
        }

        return response()->json($query->get());
    }

    /**
     * Registrar una entrega por línea.
     */
    public function store(Request $request)
    {
        $esVendedor = in_array($request->user()?->role, ['vendor', 'cashier'], true);
        $rules = [
            'proveedor_id' => ['required', 'integer', 'exists:proveedores,proveedor_id'],
            'usuario_id' => ['nullable', 'integer', 'exists:usuarios,usuario_id'],
            'fecha_hora' => ['required', 'date'],
            'cantidad_pollos' => ['required', 'integer', 'min:0'],
            'peso_total_kg' => ['required', 'numeric', 'min:0'],
            'merma_kg' => ['nullable', 'numeric', 'min:0'],
            'costo_total' => ['nullable', 'numeric', 'min:0'],
            'precio_kg' => ['nullable', 'numeric', 'min:0'],
            'tipo' => ['required', 'string', 'max:50'],
        ];

        if ($this->soportaEstadoPago()) {
            $rules['estado_pago'] = ['nullable', 'string', 'in:PENDIENTE,PAGADO'];
        }

        $validated = $request->validate($rules);

        if ($esVendedor && date('Y-m-d', strtotime($validated['fecha_hora'])) !== now('America/Lima')->toDateString()) {
            return response()->json(['message' => 'El vendedor solo puede registrar entregas del dia actual.'], 403);
        }

        $data = [
            'proveedor_id' => $validated['proveedor_id'],
            'usuario_id' => $request->user()->id,
            'fecha_hora' => $validated['fecha_hora'],
            'cantidad_pollos' => $validated['cantidad_pollos'],
            'peso_total_kg' => $validated['peso_total_kg'],
            'merma_kg' => $esVendedor ? 0.0 : ($validated['merma_kg'] ?? 0.0),
            'costo_total' => $esVendedor ? 0.0 : ($validated['costo_total'] ?? 0.0),
            'tipo' => $validated['tipo'],
        ];

        if ($this->soportaEstadoPago()) {
            $data['estado_pago'] = $esVendedor ? 'PENDIENTE' : ($validated['estado_pago'] ?? 'PENDIENTE');
        }

        $entrega = EntregaProveedor::create($data);

        return response()->json($entrega->load('proveedor'), 201);
    }

    /**
     * Actualizar una fila de entrega.
     */
    public function update(Request $request, EntregaProveedor $entregaProveedor)
    {
        $rules = [
            'fecha_hora' => ['required', 'date'],
            'cantidad_pollos' => ['required', 'integer', 'min:0'],
            'peso_total_kg' => ['required', 'numeric', 'min:0'],
            'merma_kg' => ['required', 'numeric', 'min:0'],
            'costo_total' => ['required', 'numeric', 'min:0'],
            'tipo' => ['required', 'string', 'max:50'],
        ];

        if ($this->soportaEstadoPago()) {
            $rules['estado_pago'] = ['sometimes', 'string', 'in:PENDIENTE,PAGADO'];
        }

        $validated = $request->validate($rules);

        $entregaProveedor->update($validated);

        return response()->json($entregaProveedor->load('proveedor'));
    }

    /**
     * Eliminar una fila de entrega.
     */
    public function destroy(EntregaProveedor $entregaProveedor)
    {
        $entregaProveedor->delete();

        return response()->json(['message' => 'Entrega eliminada']);
    }

    private function soportaEstadoPago(): bool
    {
        return Schema::hasColumn('entregas_proveedor', 'estado_pago');
    }
}
