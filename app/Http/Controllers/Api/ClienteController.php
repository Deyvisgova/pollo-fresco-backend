<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ClienteController extends Controller
{
    /**
     * Listar clientes con búsqueda opcional.
     */
    public function index(Request $request)
    {
        $search = trim((string) $request->query('search', ''));

        $query = Cliente::query();

        if (! $request->boolean('incluir_inactivos')) {
            $query->where('activo', true);
        }

        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $builder
                    ->where('nombres', 'like', "%{$search}%")
                    ->orWhere('apellidos', 'like', "%{$search}%")
                    ->orWhere('dni', 'like', "%{$search}%")
                    ->orWhere('ruc', 'like', "%{$search}%")
                    ->orWhere('celular', 'like', "%{$search}%")
                    ->orWhere('nombre_empresa', 'like', "%{$search}%")
                    ->orWhere('referencias', 'like', "%{$search}%");
            });
        }

        if ($request->query('orden') === 'recientes') {
            $query->orderByDesc('cliente_id');
        } else {
            $query->orderBy('nombres')->orderBy('apellidos');
        }

        if ($request->filled('limit')) {
            $limit = max(1, min((int) $request->query('limit'), 50));
            $query->limit($limit);
        }

        return response()->json($query->get());
    }

    /**
     * Guardar un nuevo cliente.
     */
    public function store(Request $request)
    {
        $validated = $this->normalizarPayload($this->validatePayload($request));

        $cliente = Cliente::create($validated);

        return response()->json($cliente, 201);
    }

    /**
     * Actualizar un cliente existente.
     */
    public function update(Request $request, Cliente $cliente)
    {
        $validated = $this->normalizarPayload($this->validatePayload($request, $cliente->cliente_id));

        $cliente->fill($validated)->save();

        return response()->json($cliente);
    }

    /**
     * Mostrar un cliente.
     */
    public function show(Cliente $cliente)
    {
        return response()->json($cliente);
    }

    /**
     * Inactivar o reactivar un cliente sin perder su historial.
     */
    public function actualizarEstado(Request $request, Cliente $cliente)
    {
        $validated = $request->validate([
            'activo' => ['required', 'boolean'],
        ]);

        $cliente->activo = (bool) $validated['activo'];
        $cliente->save();

        return response()->json([
            'message' => $cliente->activo
                ? 'Cliente reactivado correctamente.'
                : 'Cliente inactivado correctamente.',
            'cliente' => $cliente,
        ]);
    }

    /**
     * Reglas de validación compartidas.
     */
    private function validatePayload(Request $request, ?int $clienteId = null): array
    {
        return $request->validate([
            'dni' => [
                'nullable',
                'required_without:ruc',
                'digits:8',
                Rule::unique('clientes', 'dni')->ignore($clienteId, 'cliente_id'),
            ],
            'ruc' => [
                'nullable',
                'required_without:dni',
                'digits:11',
                Rule::unique('clientes', 'ruc')->ignore($clienteId, 'cliente_id'),
            ],
            'nombres' => ['nullable', 'required_with:dni', 'string', 'max:80'],
            'apellidos' => ['nullable', 'string', 'max:80'],
            'nombre_empresa' => ['nullable', 'required_with:ruc', 'string', 'max:100'],
            'celular' => ['nullable', 'digits:9'],
            'direccion' => ['nullable', 'string', 'max:200'],
            'direccion_fiscal' => ['nullable', 'string', 'max:200'],
            'referencias' => ['nullable', 'string', 'max:250'],
            'latitud' => ['nullable', 'numeric', 'between:-90,90'],
            'longitud' => ['nullable', 'numeric', 'between:-180,180'],
            'foto_frontis_url' => ['nullable', 'string', 'max:255'],
        ]);
    }

    /**
     * Normalizar datos para tablas con columnas NOT NULL.
     */
    private function normalizarPayload(array $payload): array
    {
        $payload['nombres'] = isset($payload['nombres']) ? trim((string) $payload['nombres']) : '';
        $payload['apellidos'] = isset($payload['apellidos']) ? trim((string) $payload['apellidos']) : '';
        $payload['nombre_empresa'] = isset($payload['nombre_empresa']) ? trim((string) $payload['nombre_empresa']) : '';
        $payload['celular'] = isset($payload['celular']) ? trim((string) $payload['celular']) : '';
        $payload['direccion'] = isset($payload['direccion']) ? trim((string) $payload['direccion']) : '';
        $payload['direccion_fiscal'] = isset($payload['direccion_fiscal']) ? trim((string) $payload['direccion_fiscal']) : '';
        $payload['referencias'] = isset($payload['referencias']) ? trim((string) $payload['referencias']) : '';
        $payload['foto_frontis_url'] = isset($payload['foto_frontis_url']) ? trim((string) $payload['foto_frontis_url']) : null;

        return $payload;
    }

}
