<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CmsPaginaPublicaController extends Controller
{
    public function estado(PaginaPublicaController $pagina)
    {
        $registro = $this->registro($pagina);

        return response()->json([
            'borrador' => json_decode($registro->contenido_borrador, true),
            'publicado' => json_decode($registro->contenido_publicado ?: $registro->contenido_borrador, true),
            'tiene_cambios' => $registro->contenido_borrador !== ($registro->contenido_publicado ?: $registro->contenido_borrador),
            'publicado_en' => $registro->publicado_en,
            'versiones' => DB::table('cms_versiones')->where('cms_contenido_id', $registro->cms_contenido_id)->orderByDesc('numero')->limit(15)->get(),
            'multimedia' => $this->multimedia(),
            'ofertas' => $this->ofertas(),
            'productos' => DB::table('productos')->orderBy('grupo_venta')->orderBy('nombre')->get(),
            'productos_publicos' => DB::table('cms_productos_publicos')->orderBy('orden')->get(),
        ]);
    }

    public function guardarBorrador(Request $request, PaginaPublicaController $pagina)
    {
        $contenido = $this->validarContenido($request);
        $registro = $this->registro($pagina);
        DB::table('cms_contenidos')->where('cms_contenido_id', $registro->cms_contenido_id)->update([
            'contenido_borrador' => json_encode($contenido, JSON_UNESCAPED_UNICODE),
            'actualizado_por' => $request->user()?->id,
            'updated_at' => now(),
        ]);

        return response()->json(['message' => 'Borrador guardado.', 'contenido' => $contenido]);
    }

    public function publicar(Request $request, PaginaPublicaController $pagina)
    {
        $registro = $this->registro($pagina);
        $usuarioId = $request->user()?->id;

        DB::transaction(function () use ($registro, $usuarioId) {
            $numero = ((int) DB::table('cms_versiones')->where('cms_contenido_id', $registro->cms_contenido_id)->max('numero')) + 1;
            DB::table('cms_versiones')->insert([
                'cms_contenido_id' => $registro->cms_contenido_id,
                'numero' => $numero,
                'contenido' => $registro->contenido_borrador,
                'publicado_por' => $usuarioId,
                'publicado_en' => now(),
            ]);
            DB::table('cms_contenidos')->where('cms_contenido_id', $registro->cms_contenido_id)->update([
                'contenido_publicado' => $registro->contenido_borrador,
                'publicado_por' => $usuarioId,
                'publicado_en' => now(),
                'updated_at' => now(),
            ]);
        });

        return response()->json(['message' => 'Cambios publicados correctamente.']);
    }

    public function restaurar(Request $request, int $versionId, PaginaPublicaController $pagina)
    {
        $registro = $this->registro($pagina);
        $version = DB::table('cms_versiones')->where('cms_contenido_id', $registro->cms_contenido_id)->where('cms_version_id', $versionId)->first();
        abort_unless($version, 404, 'Version no encontrada.');
        DB::table('cms_contenidos')->where('cms_contenido_id', $registro->cms_contenido_id)->update([
            'contenido_borrador' => $version->contenido,
            'actualizado_por' => $request->user()?->id,
            'updated_at' => now(),
        ]);

        return response()->json(['message' => 'Version recuperada como borrador.', 'contenido' => json_decode($version->contenido, true)]);
    }

    public function subirMultimedia(Request $request)
    {
        $datos = $request->validate([
            'archivo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,gif,mp4,webm', 'max:51200'],
            'categoria' => ['nullable', 'in:general,banners,productos,ofertas,clientes,logotipos,videos'],
            'texto_alternativo' => ['nullable', 'string', 'max:180'],
        ]);
        $archivo = $datos['archivo'];
        $mime = (string) $archivo->getMimeType();
        $tipo = Str::startsWith($mime, 'video/') ? 'video' : 'imagen';
        $extension = strtolower($archivo->getClientOriginalExtension() ?: ($tipo === 'video' ? 'mp4' : 'webp'));
        $nombre = Str::uuid() . '.' . $extension;
        $ruta = $archivo->storeAs('cms', $nombre, 'local');
        $ancho = null; $alto = null;
        if ($tipo === 'imagen' && ($dimensiones = @getimagesize($archivo->getRealPath()))) {
            [$ancho, $alto] = $dimensiones;
        }
        $id = DB::table('cms_multimedia')->insertGetId([
            'tipo' => $tipo,
            'categoria' => $datos['categoria'] ?? ($tipo === 'video' ? 'videos' : 'general'),
            'nombre_original' => $archivo->getClientOriginalName(),
            'archivo' => $ruta,
            'mime' => $mime,
            'tamano' => $archivo->getSize(),
            'ancho' => $ancho,
            'alto' => $alto,
            'texto_alternativo' => $datos['texto_alternativo'] ?? null,
            'creado_por' => $request->user()?->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['message' => 'Archivo agregado.', 'archivo' => $this->multimediaPorId($id)], 201);
    }

    public function verMultimedia(int $id)
    {
        $archivo = DB::table('cms_multimedia')->whereNull('deleted_at')->where('cms_multimedia_id', $id)->first();
        abort_unless($archivo && Storage::disk('local')->exists($archivo->archivo), 404);
        return response()->file(Storage::disk('local')->path($archivo->archivo), [
            'Content-Type' => $archivo->mime,
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }

    public function eliminarMultimedia(int $id)
    {
        $enUso = DB::table('cms_ofertas')->where('cms_multimedia_id', $id)->exists()
            || DB::table('cms_productos_publicos')->where('cms_multimedia_id', $id)->exists();
        abort_if($enUso, 422, 'El archivo esta siendo utilizado. Reemplazalo antes de eliminarlo.');
        DB::table('cms_multimedia')->where('cms_multimedia_id', $id)->update(['deleted_at' => now(), 'updated_at' => now()]);
        return response()->json(['message' => 'Archivo retirado de la biblioteca.']);
    }

    public function guardarOferta(Request $request, ?int $id = null)
    {
        $datos = $request->validate([
            'producto_id' => ['nullable', 'integer', 'exists:productos,producto_id'],
            'titulo' => ['required', 'string', 'max:150'],
            'descripcion' => ['nullable', 'string', 'max:1000'],
            'precio_normal' => ['nullable', 'numeric', 'min:0'],
            'precio_promocional' => ['nullable', 'numeric', 'min:0'],
            'cms_multimedia_id' => ['nullable', 'integer', 'exists:cms_multimedia,cms_multimedia_id'],
            'inicia_en' => ['nullable', 'date'], 'finaliza_en' => ['nullable', 'date', 'after_or_equal:inicia_en'],
            'activa' => ['required', 'boolean'], 'orden' => ['nullable', 'integer', 'min:0'],
        ]);
        $datos['updated_at'] = now();
        if ($id) {
            abort_unless(DB::table('cms_ofertas')->where('cms_oferta_id', $id)->exists(), 404);
            DB::table('cms_ofertas')->where('cms_oferta_id', $id)->update($datos);
        } else {
            $datos['creado_por'] = $request->user()?->id; $datos['created_at'] = now();
            $id = DB::table('cms_ofertas')->insertGetId($datos);
        }
        return response()->json(['message' => 'Oferta guardada.', 'oferta' => DB::table('cms_ofertas')->where('cms_oferta_id', $id)->first()]);
    }

    public function eliminarOferta(int $id)
    {
        DB::table('cms_ofertas')->where('cms_oferta_id', $id)->delete();
        return response()->json(['message' => 'Oferta eliminada.']);
    }

    public function guardarProductoPublico(Request $request, int $productoId)
    {
        $datos = $request->validate([
            'titulo_publico' => ['nullable', 'string', 'max:150'], 'descripcion' => ['nullable', 'string', 'max:1000'],
            'precio_referencia' => ['nullable', 'numeric', 'min:0'], 'cms_multimedia_id' => ['nullable', 'integer', 'exists:cms_multimedia,cms_multimedia_id'],
            'visible' => ['required', 'boolean'], 'orden' => ['nullable', 'integer', 'min:0'],
        ]);
        abort_unless(DB::table('productos')->where('producto_id', $productoId)->exists(), 404);
        $datos['updated_at'] = now();
        DB::table('cms_productos_publicos')->updateOrInsert(['producto_id' => $productoId], array_merge($datos, ['created_at' => now()]));
        return response()->json(['message' => 'Presentacion publica del producto guardada.']);
    }

    private function registro(PaginaPublicaController $pagina): object
    {
        $registro = DB::table('cms_contenidos')->where('clave', 'pagina_publica')->first();
        if ($registro) return $registro;
        $contenido = $pagina->contenido();
        $id = DB::table('cms_contenidos')->insertGetId([
            'clave' => 'pagina_publica',
            'contenido_borrador' => json_encode($contenido, JSON_UNESCAPED_UNICODE),
            'contenido_publicado' => json_encode($contenido, JSON_UNESCAPED_UNICODE),
            'publicado_en' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        return DB::table('cms_contenidos')->where('cms_contenido_id', $id)->first();
    }

    private function validarContenido(Request $request): array
    {
        return $request->validate([
            'titulo_portada' => ['required', 'string', 'max:120'], 'descripcion_portada' => ['required', 'string', 'max:500'],
            'slides' => ['required', 'array', 'min:1', 'max:12'], 'slides.*.titulo' => ['required', 'string', 'max:100'],
            'slides.*.resumen' => ['required', 'string', 'max:300'], 'slides.*.detalle' => ['nullable', 'string', 'max:400'],
            'slides.*.imagen_url' => ['nullable', 'string', 'max:500'], 'banner_nosotros_url' => ['nullable', 'string', 'max:500'],
            'banner_productos_url' => ['nullable', 'string', 'max:500'], 'banner_clientes_url' => ['nullable', 'string', 'max:500'],
            'banner_contacto_url' => ['nullable', 'string', 'max:500'], 'titulo_nosotros' => ['required', 'string', 'max:150'],
            'descripcion_nosotros' => ['required', 'string', 'max:1200'], 'mision' => ['nullable', 'string', 'max:500'],
            'vision' => ['nullable', 'string', 'max:500'], 'valores' => ['nullable', 'string', 'max:500'],
            'titulo_productos' => ['required', 'string', 'max:150'], 'descripcion_productos' => ['required', 'string', 'max:500'],
            'titulo_clientes' => ['required', 'string', 'max:150'], 'descripcion_clientes' => ['required', 'string', 'max:500'],
            'titulo_contacto' => ['required', 'string', 'max:150'], 'descripcion_contacto' => ['required', 'string', 'max:500'],
            'descripcion_footer' => ['required', 'string', 'max:500'], 'direccion' => ['nullable', 'string', 'max:250'],
            'horario' => ['nullable', 'string', 'max:150'], 'telefono' => ['nullable', 'string', 'max:30'],
            'whatsapp' => ['nullable', 'string', 'max:30'], 'correo' => ['nullable', 'email', 'max:150'],
            'facebook_url' => ['nullable', 'string', 'max:500'], 'instagram_url' => ['nullable', 'string', 'max:500'],
            'tiktok_url' => ['nullable', 'string', 'max:500'], 'mostrar_nosotros' => ['required', 'boolean'],
            'mostrar_contacto' => ['required', 'boolean'],
            'testimonios' => ['required', 'array', 'max:30'], 'testimonios.*.autor' => ['required', 'string', 'max:120'],
            'testimonios.*.texto' => ['required', 'string', 'max:500'],
        ]);
    }

    private function multimedia(): array
    {
        return DB::table('cms_multimedia')->whereNull('deleted_at')->orderByDesc('cms_multimedia_id')->get()->map(fn ($fila) => array_merge((array) $fila, ['url' => url('/api/pagina-publica/multimedia/' . $fila->cms_multimedia_id)]))->all();
    }
    private function multimediaPorId(int $id): array { $fila = DB::table('cms_multimedia')->where('cms_multimedia_id', $id)->first(); return array_merge((array) $fila, ['url' => url('/api/pagina-publica/multimedia/' . $id)]); }
    private function ofertas(): array { return DB::table('cms_ofertas')->orderBy('orden')->orderByDesc('cms_oferta_id')->get()->all(); }
}
