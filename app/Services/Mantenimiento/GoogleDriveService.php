<?php

namespace App\Services\Mantenimiento;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class GoogleDriveService
{
    public function estado(): array
    {
        $configurado = $this->configurado();
        $token = $configurado ? $this->leerToken() : null;

        return [
            'disponible' => true,
            'configurado' => $configurado,
            'conectado' => $token !== null && ! empty($token['refresh_token']),
            'carpeta_id' => (string) config('mantenimiento.google_drive.carpeta_id'),
            'carpeta_nombre' => (string) config('mantenimiento.google_drive.carpeta_nombre'),
            'ultima_sincronizacion' => $token['ultima_sincronizacion'] ?? null,
            'ultimo_archivo' => $token['ultimo_archivo'] ?? null,
            'ultimo_error' => $token['ultimo_error'] ?? null,
            'mensaje' => ! $configurado
                ? 'Falta completar la configuracion privada de Google Drive.'
                : ($token ? 'Los respaldos nuevos se guardan automaticamente en esta carpeta.' : 'Credenciales detectadas. Autoriza la cuenta de Google Drive.'),
        ];
    }

    public function subir(string $rutaLocal, string $nombre, string $tipo): array
    {
        if (! (bool) config('mantenimiento.google_drive.habilitado')) {
            throw new RuntimeException('La subida automatica a Google Drive no esta habilitada.');
        }
        if (! is_file($rutaLocal)) {
            throw new RuntimeException('El archivo local del respaldo no existe.');
        }

        $token = $this->tokenVigente();
        $metadata = json_encode([
            'name' => $nombre,
            'parents' => [(string) config('mantenimiento.google_drive.carpeta_id')],
            'description' => 'Respaldo cifrado Pollo Fresco - '.$tipo,
        ], JSON_UNESCAPED_SLASHES);
        $archivo = fopen($rutaLocal, 'rb');
        if ($archivo === false) throw new RuntimeException('No se pudo leer el respaldo para subirlo.');

        try {
            $respuesta = Http::withToken($token['access_token'])
                ->timeout(180)
                ->attach('metadata', $metadata, null, ['Content-Type' => 'application/json; charset=UTF-8'])
                ->attach('file', $archivo, $nombre, ['Content-Type' => 'application/octet-stream'])
                ->post('https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&fields=id,name,size,createdTime');
        } finally {
            fclose($archivo);
        }

        if (! $respuesta->successful()) {
            $token['ultimo_error'] = 'Google rechazo la subida del respaldo.';
            $this->guardarToken($token);
            throw new RuntimeException($token['ultimo_error']);
        }

        $token['ultima_sincronizacion'] = now()->toIso8601String();
        $token['ultimo_archivo'] = $nombre;
        $token['ultimo_error'] = null;
        $this->guardarToken($token);
        $this->aplicarRetencionDrive($tipo, $token['access_token']);

        return $respuesta->json();
    }

    public function urlAutorizacion(int $usuarioId): string
    {
        $credenciales = $this->credenciales();
        $state = Str::random(64);
        Cache::put('google-drive-oauth:'.$state, ['usuario_id' => $usuarioId], now()->addMinutes(10));

        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $credenciales['client_id'],
            'redirect_uri' => config('mantenimiento.google_drive.redirect_uri'),
            'response_type' => 'code',
            'scope' => 'https://www.googleapis.com/auth/drive',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => $state,
        ]);
    }

    public function completarAutorizacion(string $code, string $state): void
    {
        $sesion = Cache::pull('google-drive-oauth:'.$state);
        if (! is_array($sesion)) {
            throw new RuntimeException('La autorizacion vencio o no es valida. Intenta conectar nuevamente.');
        }

        $credenciales = $this->credenciales();
        $respuesta = Http::asForm()->timeout(30)->post('https://oauth2.googleapis.com/token', [
            'code' => $code,
            'client_id' => $credenciales['client_id'],
            'client_secret' => $credenciales['client_secret'],
            'redirect_uri' => config('mantenimiento.google_drive.redirect_uri'),
            'grant_type' => 'authorization_code',
        ]);

        if (! $respuesta->successful()) {
            throw new RuntimeException('Google no pudo completar la autorizacion.');
        }

        $token = $respuesta->json();
        $token['obtenido_en'] = now()->toIso8601String();
        $this->guardarToken($token);
    }

    public function probar(): array
    {
        $token = $this->tokenVigente();
        $carpetaId = trim((string) config('mantenimiento.google_drive.carpeta_id'));
        $respuesta = Http::withToken($token['access_token'])->timeout(30)->get(
            'https://www.googleapis.com/drive/v3/files/'.rawurlencode($carpetaId),
            ['fields' => 'id,name,mimeType', 'supportsAllDrives' => 'true']
        );

        if (! $respuesta->successful() || $respuesta->json('mimeType') !== 'application/vnd.google-apps.folder') {
            throw new RuntimeException('No se pudo acceder a la carpeta configurada en Google Drive.');
        }

        $token['ultima_sincronizacion'] = now()->toIso8601String();
        $this->guardarToken($token);

        return ['nombre' => $respuesta->json('name'), 'id' => $respuesta->json('id')];
    }

    private function aplicarRetencionDrive(string $tipo, string $accessToken): void
    {
        $limite = config('mantenimiento.retencion.'.$tipo);
        if (! is_int($limite) || $limite < 1) return;

        $carpeta = str_replace("'", "\\'", (string) config('mantenimiento.google_drive.carpeta_id'));
        $prefijo = str_replace("'", "\\'", 'pollo-fresco_'.$tipo.'_');
        $respuesta = Http::withToken($accessToken)->timeout(60)->get('https://www.googleapis.com/drive/v3/files', [
            'q' => "'{$carpeta}' in parents and name contains '{$prefijo}' and trashed = false",
            'fields' => 'files(id,name,createdTime)',
            'orderBy' => 'createdTime desc',
            'pageSize' => 100,
        ]);
        if (! $respuesta->successful()) return;

        foreach (array_slice($respuesta->json('files', []), $limite) as $archivo) {
            if (! empty($archivo['id'])) {
                Http::withToken($accessToken)->timeout(30)->delete('https://www.googleapis.com/drive/v3/files/'.rawurlencode($archivo['id']));
            }
        }
    }

    private function tokenVigente(): array
    {
        $token = $this->leerToken();
        if (! $token || empty($token['refresh_token'])) {
            throw new RuntimeException('Google Drive todavia no esta conectado.');
        }

        $obtenido = strtotime((string) ($token['obtenido_en'] ?? '')) ?: 0;
        $vence = $obtenido + (int) ($token['expires_in'] ?? 0) - 60;
        if (! empty($token['access_token']) && time() < $vence) {
            return $token;
        }

        $credenciales = $this->credenciales();
        $respuesta = Http::asForm()->timeout(30)->post('https://oauth2.googleapis.com/token', [
            'client_id' => $credenciales['client_id'],
            'client_secret' => $credenciales['client_secret'],
            'refresh_token' => $token['refresh_token'],
            'grant_type' => 'refresh_token',
        ]);
        if (! $respuesta->successful()) {
            throw new RuntimeException('Google Drive requiere una nueva autorizacion.');
        }

        $renovado = array_merge($token, $respuesta->json(), ['obtenido_en' => now()->toIso8601String()]);
        $this->guardarToken($renovado);
        return $renovado;
    }

    private function configurado(): bool
    {
        $ruta = trim((string) config('mantenimiento.google_drive.credenciales'));
        return $ruta !== '' && is_file($ruta)
            && trim((string) config('mantenimiento.google_drive.carpeta_id')) !== ''
            && trim((string) config('mantenimiento.google_drive.redirect_uri')) !== '';
    }

    private function credenciales(): array
    {
        if (! $this->configurado()) {
            throw new RuntimeException('La configuracion de Google Drive esta incompleta.');
        }
        $json = json_decode((string) file_get_contents((string) config('mantenimiento.google_drive.credenciales')), true);
        $datos = $json['web'] ?? null;
        if (! is_array($datos) || empty($datos['client_id']) || empty($datos['client_secret'])) {
            throw new RuntimeException('El JSON debe pertenecer a una aplicacion web de Google.');
        }
        return $datos;
    }

    private function rutaToken(): string
    {
        return storage_path('app/secure/google-drive-token.enc');
    }

    private function leerToken(): ?array
    {
        $ruta = $this->rutaToken();
        if (! is_file($ruta)) return null;
        try {
            $datos = json_decode(Crypt::decryptString((string) file_get_contents($ruta)), true);
            return is_array($datos) ? $datos : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function guardarToken(array $token): void
    {
        $ruta = $this->rutaToken();
        if (! is_dir(dirname($ruta))) mkdir(dirname($ruta), 0700, true);
        file_put_contents($ruta, Crypt::encryptString(json_encode($token, JSON_UNESCAPED_SLASHES)), LOCK_EX);
        @chmod($ruta, 0600);
    }
}
