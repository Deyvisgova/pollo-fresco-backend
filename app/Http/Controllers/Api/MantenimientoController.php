<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Mantenimiento\RespaldoBaseDatosService;
use App\Services\Mantenimiento\GoogleDriveService;
use Illuminate\Support\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

class MantenimientoController extends Controller
{
    public function __construct(
        private readonly RespaldoBaseDatosService $respaldos,
        private readonly GoogleDriveService $googleDrive
    )
    {
    }

    public function index(Request $request)
    {
        $this->autorizarAdministrador($request);

        return response()->json([
            'respaldos' => $this->respaldos->listar(),
            'auditoria' => DB::table('mantenimiento_auditorias')
                ->orderByDesc('creado_en')
                ->limit(30)
                ->get()
                ->map(function (object $registro) {
                    $registro->creado_en = Carbon::parse($registro->creado_en, 'UTC')->toIso8601String();
                    return $registro;
                }),
            'programacion' => [
                'diario' => '02:00',
                'semanal' => 'Domingo 02:30',
                'mensual' => 'Dia 1 a las 03:00',
            ],
            'google_drive' => $this->googleDrive->estado(),
        ]);
    }

    public function autorizarGoogleDrive(Request $request)
    {
        $this->autorizarAdministrador($request);
        return response()->json(['url' => $this->googleDrive->urlAutorizacion((int) $request->user()->usuario_id)]);
    }

    public function callbackGoogleDrive(Request $request)
    {
        $frontend = rtrim((string) config('mantenimiento.google_drive.frontend_url'), '/');
        try {
            abort_if($request->filled('error'), 422, 'Google cancelo la autorizacion.');
            $datos = $request->validate(['code' => ['required', 'string'], 'state' => ['required', 'string']]);
            $this->googleDrive->completarAutorizacion($datos['code'], $datos['state']);
            return redirect($frontend.'/privado/mantenimiento?google_drive=conectado');
        } catch (Throwable $e) {
            return redirect($frontend.'/privado/mantenimiento?google_drive=error');
        }
    }

    public function probarGoogleDrive(Request $request)
    {
        $this->autorizarAdministrador($request);
        $carpeta = $this->googleDrive->probar();
        return response()->json(['message' => 'Conexion correcta con la carpeta '.$carpeta['nombre'].'.']);
    }

    public function crearRespaldo(Request $request)
    {
        $this->autorizarAdministrador($request);

        try {
            $respaldo = $this->respaldos->crear('manual');
            $subidoDrive = false;
            $detalle = 'Copia local creada.';
            try {
                $this->googleDrive->subir($this->respaldos->rutaDescarga($respaldo['archivo']), $respaldo['archivo'], 'manual');
                $subidoDrive = true;
                $detalle = 'Copia local y Google Drive completadas.';
            } catch (Throwable $e) {
                $detalle = 'Copia local creada; Google Drive pendiente: '.$e->getMessage();
            }
            $this->auditar($request, 'crear_respaldo', $respaldo['archivo'], $subidoDrive ? 'completado' : 'parcial', $detalle);

            return response()->json([
                'message' => $subidoDrive
                    ? 'Respaldo cifrado creado y guardado en Google Drive.'
                    : 'Respaldo local creado, pero no pudo subirse a Google Drive.',
                'respaldo' => $respaldo,
                'google_drive' => $subidoDrive,
            ], 201);
        } catch (Throwable $e) {
            $this->auditar($request, 'crear_respaldo', null, 'fallido', $e->getMessage());
            throw $e;
        }
    }

    public function descargar(Request $request, string $archivo)
    {
        $this->autorizarAdministrador($request);
        $ruta = $this->respaldos->rutaDescarga($archivo);
        $this->auditar($request, 'descargar_respaldo', $archivo);

        return response()->download($ruta, $archivo, ['Content-Type' => 'application/octet-stream']);
    }

    public function restaurar(Request $request, string $archivo)
    {
        $this->autorizarAdministrador($request);
        $datos = $request->validate([
            'password' => ['required', 'string', 'max:255'],
            'confirmacion' => ['required', Rule::in(['RESTAURAR'])],
        ]);
        $this->validarPassword($request, $datos['password']);

        try {
            $resultado = $this->respaldos->restaurar($archivo, $request->user());
            $this->auditar($request, 'restaurar_respaldo', $archivo, 'completado', 'Respaldo de seguridad: '.$resultado['respaldo_seguridad']);

            return response()->json([
                'message' => 'Base de datos restaurada. Inicia sesion nuevamente.',
                'resultado' => $resultado,
                'cerrar_sesion' => true,
            ]);
        } catch (Throwable $e) {
            $this->auditar($request, 'restaurar_respaldo', $archivo, 'fallido', $e->getMessage());
            throw $e;
        }
    }

    public function restablecerFabrica(Request $request)
    {
        $this->autorizarAdministrador($request);
        $datos = $request->validate([
            'password' => ['required', 'string', 'max:255'],
            'confirmacion' => ['required', Rule::in(['RESTABLECER'])],
        ]);
        $this->validarPassword($request, $datos['password']);

        try {
            $resultado = $this->respaldos->restablecerFabrica($request->user());
            $this->auditar($request, 'restablecer_fabrica', $resultado['respaldo_seguridad'], 'completado', 'Administrador conservado: '.$resultado['administrador_conservado']);

            return response()->json([
                'message' => 'Sistema restablecido de fábrica. Ya puedes configurarlo para la nueva empresa.',
                'resultado' => $resultado,
                'cerrar_sesion' => true,
            ]);
        } catch (Throwable $e) {
            $this->auditar($request, 'restablecer_fabrica', null, 'fallido', $e->getMessage());
            throw $e;
        }
    }

    private function autorizarAdministrador(Request $request): void
    {
        abort_unless($request->user()?->role === 'admin', 403, 'Solo un administrador puede usar el mantenimiento.');
    }

    private function validarPassword(Request $request, string $password): void
    {
        abort_unless(Hash::check($password, (string) $request->user()?->password_hash), 422, 'La contrasena del administrador no es correcta.');
    }

    private function auditar(Request $request, string $accion, ?string $archivo, string $estado = 'completado', ?string $detalle = null): void
    {
        try {
            DB::table('mantenimiento_auditorias')->insert([
                'usuario_id' => $request->user()?->usuario_id,
                'usuario' => $request->user()?->usuario,
                'accion' => $accion,
                'archivo' => $archivo,
                'estado' => $estado,
                'detalle' => $detalle,
                'ip' => $request->ip(),
                'creado_en' => now(),
            ]);
        } catch (Throwable) {
            // La operacion principal no debe quedar oculta por un fallo secundario de auditoria.
        }
    }
}
