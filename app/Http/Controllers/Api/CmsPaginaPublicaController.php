<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CmsPaginaPublicaController extends Controller
{
    public function estado(PaginaPublicaController $pagina)
    {
        $registro = $this->registro($pagina);
        $base = $pagina->contenido();
        $borrador = array_replace_recursive($base, json_decode($registro->contenido_borrador, true) ?: []);
        $publicado = array_replace_recursive($base, json_decode($registro->contenido_publicado ?: $registro->contenido_borrador, true) ?: []);
        $borrador = $this->limpiarBannersAntiguos($borrador);
        $publicado = $this->limpiarBannersAntiguos($publicado);

        return response()->json([
            'borrador' => $borrador,
            'publicado' => $publicado,
            'tiene_cambios' => $registro->contenido_borrador !== ($registro->contenido_publicado ?: $registro->contenido_borrador),
            'publicado_en' => $registro->publicado_en,
            'versiones' => DB::table('cms_versiones')->where('cms_contenido_id', $registro->cms_contenido_id)->orderByDesc('numero')->limit(15)->get(),
            'multimedia' => $this->multimedia(),
            'ofertas' => $this->ofertas(),
            'catalogo_publico' => $this->catalogoPublico(),
        ]);
    }

    public function listarProductosCatalogo()
    {
        return response()->json($this->catalogoPublico());
    }

    public function guardarProductoCatalogo(Request $request, ?int $id = null)
    {
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'min:2', 'max:150'],
            'categoria' => ['required', 'string', 'min:1', 'max:80'],
            'precio_referencia' => ['nullable', 'numeric', 'min:0'],
            'descripcion' => ['nullable', 'string', 'max:1000'],
            'cms_multimedia_id' => ['nullable', 'integer'],
            'visible' => ['required', 'boolean'],
            'orden' => ['required', 'integer', 'min:0'],
        ]);

        $datos['nombre'] = trim($datos['nombre']);
        $datos['categoria'] = trim($datos['categoria']);
        abort_if(mb_strlen($datos['nombre']) < 2, 422, 'El nombre debe tener al menos 2 caracteres.');
        abort_if($datos['categoria'] === '', 422, 'Escribe una categoría.');

        if (! empty($datos['cms_multimedia_id'])) {
            $imagenValida = DB::table('cms_multimedia')
                ->where('cms_multimedia_id', $datos['cms_multimedia_id'])
                ->where('tipo', 'imagen')
                ->where('categoria', 'productos')
                ->whereNull('deleted_at')
                ->exists();
            abort_unless($imagenValida, 422, 'La foto debe subirse desde la ficha del producto.');
        }

        if ($id !== null) {
            abort_unless(DB::table('cms_catalogo_publico')->where('cms_catalogo_publico_id', $id)->exists(), 404, 'Producto público no encontrado.');
        }

        $datos['updated_at'] = now();
        if ($id === null) {
            $datos['created_at'] = now();
            $id = DB::table('cms_catalogo_publico')->insertGetId($datos);
        } else {
            DB::table('cms_catalogo_publico')->where('cms_catalogo_publico_id', $id)->update($datos);
        }

        $this->limpiarCachePublica();

        return response()->json([
            'message' => 'Producto del catálogo público guardado.',
            'producto' => $this->catalogoPublicoPorId($id),
        ], $request->isMethod('post') ? 201 : 200);
    }

    public function eliminarProductoCatalogo(int $id)
    {
        $eliminados = DB::table('cms_catalogo_publico')->where('cms_catalogo_publico_id', $id)->delete();
        abort_unless($eliminados, 404, 'Producto público no encontrado.');

        $this->limpiarCachePublica();

        return response()->json(['message' => 'Producto retirado del catálogo público.']);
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

        $this->limpiarCachePublica();

        return response()->json(['message' => 'Cambios publicados correctamente.']);
    }

    public function restaurar(Request $request, int $versionId, PaginaPublicaController $pagina)
    {
        $registro = $this->registro($pagina);
        $version = DB::table('cms_versiones')->where('cms_contenido_id', $registro->cms_contenido_id)->where('cms_version_id', $versionId)->first();
        abort_unless($version, 404, 'Version no encontrada.');
        $contenido = $this->limpiarBannersAntiguos(array_replace_recursive($pagina->contenido(), json_decode($version->contenido, true) ?: []));
        DB::table('cms_contenidos')->where('cms_contenido_id', $registro->cms_contenido_id)->update([
            'contenido_borrador' => json_encode($contenido, JSON_UNESCAPED_UNICODE),
            'actualizado_por' => $request->user()?->id,
            'updated_at' => now(),
        ]);

        return response()->json(['message' => 'Version recuperada como borrador.', 'contenido' => $contenido]);
    }

    public function subirMultimedia(Request $request)
    {
        $datos = $request->validate([
            'archivo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,avif,gif,mp4,webm', 'max:51200'],
            'categoria' => ['nullable', 'in:general,banners,productos,ofertas,clientes,logotipos,videos'],
            'perfil' => ['nullable', 'in:general,carrusel,banner,campana,producto,oferta,logo_cliente,imagen_inicio'],
            'texto_alternativo' => ['nullable', 'string', 'max:180'],
        ]);
        $archivo = $datos['archivo'];
        $mime = (string) $archivo->getMimeType();
        $tipo = Str::startsWith($mime, 'video/') ? 'video' : 'imagen';
        $perfil = (string) ($datos['perfil'] ?? 'general');
        $dimensionesObjetivo = $tipo === 'imagen' ? $this->dimensionesPerfil($perfil) : null;
        $extension = $dimensionesObjetivo ? 'webp' : strtolower($archivo->getClientOriginalExtension() ?: ($tipo === 'video' ? 'mp4' : 'webp'));
        $nombre = Str::uuid().'.'.$extension;
        $ruta = 'cms/'.$nombre;
        $ancho = null;
        $alto = null;
        if ($dimensionesObjetivo) {
            $destino = Storage::disk('local')->path($ruta);
            File::ensureDirectoryExists(dirname($destino));
            $guardada = in_array($perfil, ['logo_cliente', 'banner'], true)
                ? $this->guardarImagenContenida(
                    $archivo->getRealPath(),
                    $mime,
                    $destino,
                    $dimensionesObjetivo[0],
                    $dimensionesObjetivo[1],
                    $perfil === 'logo_cliente' ? 16 : 0
                )
                : $this->guardarImagenAdaptada($archivo->getRealPath(), $mime, $destino, $dimensionesObjetivo[0], $dimensionesObjetivo[1]);
            abort_unless(
                $guardada,
                422,
                'La imagen no se pudo adaptar. Usa JPG, PNG, WebP o AVIF.'
            );
            [$ancho, $alto] = $dimensionesObjetivo;
            $mime = 'image/webp';
        } else {
            $ruta = $archivo->storeAs('cms', $nombre, 'local');
            if ($tipo === 'imagen' && ($dimensiones = @getimagesize($archivo->getRealPath()))) {
                [$ancho, $alto] = $dimensiones;
            }
        }
        $tamano = Storage::disk('local')->size($ruta);
        $id = DB::table('cms_multimedia')->insertGetId([
            'tipo' => $tipo,
            'categoria' => $datos['categoria'] ?? ($tipo === 'video' ? 'videos' : 'general'),
            'nombre_original' => $archivo->getClientOriginalName(),
            'archivo' => $ruta,
            'mime' => $mime,
            'tamano' => $tamano,
            'ancho' => $ancho,
            'alto' => $alto,
            'texto_alternativo' => $datos['texto_alternativo'] ?? null,
            'creado_por' => $request->user()?->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['message' => 'Archivo agregado.', 'archivo' => $this->multimediaPorId($id)], 201);
    }

    public function verMultimedia(Request $request, int $id)
    {
        $archivo = DB::table('cms_multimedia')->whereNull('deleted_at')->where('cms_multimedia_id', $id)->first();
        abort_unless($archivo && Storage::disk('local')->exists($archivo->archivo), 404);

        $rutaOriginal = Storage::disk('local')->path($archivo->archivo);
        $rutaRespuesta = $rutaOriginal;
        $mimeRespuesta = (string) $archivo->mime;

        if ($archivo->tipo === 'imagen' && ! Str::contains($mimeRespuesta, 'gif')) {
            $anchoSolicitado = max(1, (int) $request->query('w', 0));
            if ($anchoSolicitado > 0) {
                $ancho = $this->anchoPermitido($anchoSolicitado, (int) ($archivo->ancho ?: 1600));
                $formato = $this->formatoPreferido($request);
                $variante = $this->crearVarianteImagen($archivo, $rutaOriginal, $ancho, $formato);
                if ($variante) {
                    $rutaRespuesta = $variante;
                    $mimeRespuesta = $formato === 'avif' ? 'image/avif' : 'image/webp';
                }
            }
        }

        return response()->file($rutaRespuesta, [
            'Content-Type' => $mimeRespuesta,
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'Vary' => 'Accept',
        ]);
    }

    public function eliminarMultimedia(int $id)
    {
        $archivo = DB::table('cms_multimedia')->whereNull('deleted_at')->where('cms_multimedia_id', $id)->first();
        abort_unless($archivo, 404, 'Archivo no encontrado.');

        $desvinculados = DB::transaction(function () use ($id) {
            $ofertas = DB::table('cms_ofertas')->where('cms_multimedia_id', $id)->update(['cms_multimedia_id' => null, 'updated_at' => now()]);
            $productos = Schema::hasTable('cms_productos_publicos')
                ? DB::table('cms_productos_publicos')->where('cms_multimedia_id', $id)->update(['cms_multimedia_id' => null, 'updated_at' => now()])
                : 0;
            $catalogo = DB::table('cms_catalogo_publico')->where('cms_multimedia_id', $id)->update(['cms_multimedia_id' => null, 'updated_at' => now()]);
            $contenidos = 0;
            $fragmento = '/api/pagina-publica/multimedia/'.$id;

            DB::table('cms_contenidos')->get()->each(function ($registro) use ($fragmento, &$contenidos) {
                $cambios = [];
                foreach (['contenido_borrador', 'contenido_publicado'] as $campo) {
                    if (! $registro->{$campo}) {
                        continue;
                    }
                    $contenido = json_decode($registro->{$campo}, true);
                    if (! is_array($contenido)) {
                        continue;
                    }
                    $modificado = false;
                    array_walk_recursive($contenido, function (&$valor) use ($fragmento, &$modificado) {
                        if (is_string($valor) && str_contains($valor, $fragmento)) {
                            $valor = '';
                            $modificado = true;
                        }
                    });
                    if ($modificado) {
                        $cambios[$campo] = json_encode($contenido, JSON_UNESCAPED_UNICODE);
                    }
                }
                if ($cambios) {
                    $cambios['updated_at'] = now();
                    DB::table('cms_contenidos')->where('cms_contenido_id', $registro->cms_contenido_id)->update($cambios);
                    $contenidos++;
                }
            });

            DB::table('cms_multimedia')->where('cms_multimedia_id', $id)->update(['deleted_at' => now(), 'updated_at' => now()]);

            $this->limpiarCachePublica();

            return $ofertas + $productos + $catalogo + $contenidos;
        });
        File::deleteDirectory(Storage::disk('local')->path('cms-variants/'.$id));

        return response()->json(['message' => 'Archivo retirado de la biblioteca.', 'desvinculados' => $desvinculados]);
    }

    public function guardarOferta(Request $request, ?int $id = null)
    {
        $datos = $request->validate([
            'cms_catalogo_publico_id' => ['nullable', 'integer', 'exists:cms_catalogo_publico,cms_catalogo_publico_id'],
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
            $datos['creado_por'] = $request->user()?->id;
            $datos['created_at'] = now();
            $id = DB::table('cms_ofertas')->insertGetId($datos);
        }
        $this->limpiarCachePublica();

        return response()->json(['message' => 'Oferta guardada.', 'oferta' => DB::table('cms_ofertas')->where('cms_oferta_id', $id)->first()]);
    }

    public function eliminarOferta(int $id)
    {
        DB::table('cms_ofertas')->where('cms_oferta_id', $id)->delete();
        $this->limpiarCachePublica();

        return response()->json(['message' => 'Oferta eliminada.']);
    }

    private function limpiarCachePublica(): void
    {
        Cache::forget('pagina-publica:contenido:v1');
    }

    private function limpiarBannersAntiguos(array $contenido): array
    {
        foreach (['nosotros', 'productos', 'ofertas', 'clientes', 'contacto'] as $pagina) {
            $campo = 'banner_'.$pagina.'_url';
            if (str_starts_with((string) ($contenido[$campo] ?? ''), 'assets/images/banners-paginas/')) {
                $contenido[$campo] = '';
            }
        }

        return $contenido;
    }

    private function registro(PaginaPublicaController $pagina): object
    {
        $registro = DB::table('cms_contenidos')->where('clave', 'pagina_publica')->first();
        if ($registro) {
            return $registro;
        }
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
            'imagen_inicio_url' => ['nullable', 'string', 'max:500'],
            'inicio_bloques' => ['required', 'array'],
            'inicio_bloques.confianza' => ['required', 'array', 'size:4'],
            'inicio_bloques.confianza.*.titulo' => ['required', 'string', 'max:80'],
            'inicio_bloques.confianza.*.detalle' => ['required', 'string', 'max:120'],
            'inicio_bloques.presentacion' => ['required', 'array'],
            'inicio_bloques.presentacion.etiqueta' => ['required', 'string', 'max:80'],
            'inicio_bloques.presentacion.texto_apoyo' => ['required', 'string', 'max:500'],
            'inicio_bloques.presentacion.nota_superior' => ['required', 'string', 'max:120'],
            'inicio_bloques.presentacion.nota_principal' => ['required', 'string', 'max:120'],
            'inicio_bloques.catalogo' => ['required', 'array'],
            'inicio_bloques.catalogo.etiqueta' => ['required', 'string', 'max:80'],
            'inicio_bloques.catalogo.titulo' => ['required', 'string', 'max:160'],
            'inicio_bloques.catalogo.descripcion' => ['required', 'string', 'max:300'],
            'inicio_bloques.catalogo.lineas' => ['required', 'array', 'size:3'],
            'inicio_bloques.catalogo.lineas.*.etiqueta' => ['required', 'string', 'max:80'],
            'inicio_bloques.catalogo.lineas.*.titulo' => ['required', 'string', 'max:100'],
            'inicio_bloques.catalogo.lineas.*.descripcion' => ['required', 'string', 'max:350'],
            'inicio_bloques.proceso' => ['required', 'array'],
            'inicio_bloques.proceso.etiqueta' => ['required', 'string', 'max:80'],
            'inicio_bloques.proceso.titulo' => ['required', 'string', 'max:160'],
            'inicio_bloques.proceso.descripcion' => ['required', 'string', 'max:350'],
            'inicio_bloques.proceso.pasos' => ['required', 'array', 'size:3'],
            'inicio_bloques.proceso.pasos.*.titulo' => ['required', 'string', 'max:100'],
            'inicio_bloques.proceso.pasos.*.descripcion' => ['required', 'string', 'max:300'],
            'inicio_bloques.razones' => ['required', 'array'],
            'inicio_bloques.razones.etiqueta' => ['required', 'string', 'max:80'],
            'inicio_bloques.razones.titulo' => ['required', 'string', 'max:220'],
            'inicio_bloques.razones.items' => ['required', 'array', 'size:3'],
            'inicio_bloques.razones.items.*.titulo' => ['required', 'string', 'max:100'],
            'inicio_bloques.razones.items.*.descripcion' => ['required', 'string', 'max:350'],
            'inicio_bloques.cierre' => ['required', 'array'],
            'inicio_bloques.cierre.etiqueta' => ['required', 'string', 'max:100'],
            'inicio_bloques.cierre.titulo' => ['required', 'string', 'max:180'],
            'slides' => ['required', 'array', 'min:1', 'max:12'], 'slides.*.titulo' => ['required', 'string', 'max:100'],
            'slides.*.resumen' => ['required', 'string', 'max:300'], 'slides.*.detalle' => ['nullable', 'string', 'max:400'],
            'slides.*.imagen_url' => ['nullable', 'string', 'max:500'], 'banner_nosotros_url' => ['nullable', 'string', 'max:500'],
            'banner_productos_url' => ['nullable', 'string', 'max:500'], 'banner_ofertas_url' => ['nullable', 'string', 'max:500'],
            'banner_clientes_url' => ['nullable', 'string', 'max:500'],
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
            'logos_clientes' => ['required', 'array', 'max:30'],
            'logos_clientes.*.nombre' => ['required', 'string', 'max:120'],
            'logos_clientes.*.imagen_url' => ['nullable', 'string', 'max:500'],
            'logos_clientes.*.enlace' => ['nullable', 'string', 'max:500'],
        ]);
    }

    private function multimedia(): array
    {
        return DB::table('cms_multimedia')->whereNull('deleted_at')->orderByDesc('cms_multimedia_id')->get()->map(fn ($fila) => array_merge((array) $fila, ['url' => url('/api/pagina-publica/multimedia/'.$fila->cms_multimedia_id)]))->all();
    }

    private function catalogoPublico(): array
    {
        return DB::table('cms_catalogo_publico as cp')
            ->leftJoin('cms_multimedia as m', function ($join) {
                $join->on('m.cms_multimedia_id', '=', 'cp.cms_multimedia_id')->whereNull('m.deleted_at');
            })
            ->orderBy('cp.orden')->orderBy('cp.cms_catalogo_publico_id')
            ->select('cp.*', 'm.cms_multimedia_id as imagen_id')
            ->get()->map(function ($producto) {
                $fila = (array) $producto;
                $fila['visible'] = (bool) $producto->visible;
                $fila['orden'] = (int) $producto->orden;
                $fila['precio_referencia'] = $producto->precio_referencia !== null ? (float) $producto->precio_referencia : null;
                $fila['imagen_url'] = $producto->imagen_id ? url('/api/pagina-publica/multimedia/'.$producto->imagen_id) : null;

                return $fila;
            })->all();
    }

    private function catalogoPublicoPorId(int $id): array
    {
        $producto = DB::table('cms_catalogo_publico as cp')
            ->leftJoin('cms_multimedia as m', function ($join) {
                $join->on('m.cms_multimedia_id', '=', 'cp.cms_multimedia_id')->whereNull('m.deleted_at');
            })
            ->where('cp.cms_catalogo_publico_id', $id)
            ->select('cp.*', 'm.cms_multimedia_id as imagen_id')
            ->first();

        abort_unless($producto, 404, 'Producto público no encontrado.');
        $fila = (array) $producto;
        $fila['visible'] = (bool) $producto->visible;
        $fila['orden'] = (int) $producto->orden;
        $fila['precio_referencia'] = $producto->precio_referencia !== null ? (float) $producto->precio_referencia : null;
        $fila['imagen_url'] = $producto->imagen_id ? url('/api/pagina-publica/multimedia/'.$producto->imagen_id) : null;

        return $fila;
    }

    private function multimediaPorId(int $id): array
    {
        $fila = DB::table('cms_multimedia')->where('cms_multimedia_id', $id)->first();

        return array_merge((array) $fila, ['url' => url('/api/pagina-publica/multimedia/'.$id)]);
    }

    private function ofertas(): array
    {
        return DB::table('cms_ofertas')->orderBy('orden')->orderByDesc('cms_oferta_id')->get()->all();
    }

    private function anchoPermitido(int $solicitado, int $anchoOriginal): int
    {
        $anchos = [360, 480, 640, 768, 960, 1280, 1600];
        $seleccionado = 1600;
        foreach ($anchos as $ancho) {
            if ($solicitado <= $ancho) {
                $seleccionado = $ancho;
                break;
            }
        }

        return min($seleccionado, max(1, $anchoOriginal));
    }

    private function dimensionesPerfil(string $perfil): ?array
    {
        return match ($perfil) {
            'carrusel' => [1600, 700],
            'banner' => [1600, 420],
            'campana' => [1600, 600],
            'producto' => [900, 650],
            'oferta' => [1200, 750],
            'logo_cliente' => [480, 240],
            'imagen_inicio' => null,
            default => null,
        };
    }

    private function guardarImagenContenida(
        string $origenRuta,
        string $mime,
        string $destinoRuta,
        int $anchoFinal,
        int $altoFinal,
        int $margen = 0
    ): bool {
        $contenido = @File::get($origenRuta);
        $origen = $contenido ? @imagecreatefromstring($contenido) : false;
        if (! $origen) {
            return false;
        }
        $origen = $this->orientarImagen($origen, $origenRuta, $mime);

        $anchoOrigen = imagesx($origen);
        $altoOrigen = imagesy($origen);
        $anchoDisponible = max(1, $anchoFinal - ($margen * 2));
        $altoDisponible = max(1, $altoFinal - ($margen * 2));
        $escala = min($anchoDisponible / $anchoOrigen, $altoDisponible / $altoOrigen);
        $ancho = max(1, (int) round($anchoOrigen * $escala));
        $alto = max(1, (int) round($altoOrigen * $escala));
        $x = (int) floor(($anchoFinal - $ancho) / 2);
        $y = (int) floor(($altoFinal - $alto) / 2);

        $destino = imagecreatetruecolor($anchoFinal, $altoFinal);
        imagealphablending($destino, false);
        imagesavealpha($destino, true);
        $transparente = imagecolorallocatealpha($destino, 0, 0, 0, 127);
        imagefilledrectangle($destino, 0, 0, $anchoFinal, $altoFinal, $transparente);
        imagecopyresampled($destino, $origen, $x, $y, 0, 0, $ancho, $alto, $anchoOrigen, $altoOrigen);
        $guardado = imagewebp($destino, $destinoRuta, 86);
        imagedestroy($origen);
        imagedestroy($destino);

        return $guardado;
    }

    private function guardarImagenAdaptada(string $origenRuta, string $mime, string $destinoRuta, int $anchoFinal, int $altoFinal): bool
    {
        $contenido = @File::get($origenRuta);
        $origen = $contenido ? @imagecreatefromstring($contenido) : false;
        if (! $origen) {
            return false;
        }
        $origen = $this->orientarImagen($origen, $origenRuta, $mime);

        $anchoOrigen = imagesx($origen);
        $altoOrigen = imagesy($origen);
        $escala = max($anchoFinal / $anchoOrigen, $altoFinal / $altoOrigen);
        $recorteAncho = max(1, (int) round($anchoFinal / $escala));
        $recorteAlto = max(1, (int) round($altoFinal / $escala));
        $origenX = max(0, (int) floor(($anchoOrigen - $recorteAncho) / 2));
        $origenY = max(0, (int) floor(($altoOrigen - $recorteAlto) / 2));

        $destino = imagecreatetruecolor($anchoFinal, $altoFinal);
        if (! $destino) {
            imagedestroy($origen);

            return false;
        }
        imagealphablending($destino, false);
        imagesavealpha($destino, true);
        $transparente = imagecolorallocatealpha($destino, 0, 0, 0, 127);
        imagefilledrectangle($destino, 0, 0, $anchoFinal, $altoFinal, $transparente);
        imagecopyresampled(
            $destino, $origen,
            0, 0, $origenX, $origenY,
            $anchoFinal, $altoFinal, $recorteAncho, $recorteAlto
        );
        $guardado = @imagewebp($destino, $destinoRuta, 82);
        imagedestroy($origen);
        imagedestroy($destino);

        return $guardado;
    }

    private function orientarImagen(\GdImage $imagen, string $ruta, string $mime): \GdImage
    {
        if ($mime !== 'image/jpeg' || ! function_exists('exif_read_data')) {
            return $imagen;
        }
        $exif = @exif_read_data($ruta);
        $orientacion = (int) (is_array($exif) ? ($exif['Orientation'] ?? 1) : 1);
        $rotada = match ($orientacion) {
            3 => imagerotate($imagen, 180, 0),
            6 => imagerotate($imagen, -90, 0),
            8 => imagerotate($imagen, 90, 0),
            default => false,
        };
        if (! $rotada) {
            return $imagen;
        }
        imagedestroy($imagen);

        return $rotada;
    }

    private function formatoPreferido(Request $request): string
    {
        $solicitado = strtolower((string) $request->query('format', 'auto'));
        if ($solicitado === 'avif' && function_exists('imageavif')) {
            return 'avif';
        }
        if ($solicitado === 'webp') {
            return 'webp';
        }
        $aceptaAvif = Str::contains(strtolower((string) $request->header('Accept')), 'image/avif');

        return $aceptaAvif && function_exists('imageavif') ? 'avif' : 'webp';
    }

    private function crearVarianteImagen(object $archivo, string $rutaOriginal, int $ancho, string $formato): ?string
    {
        $firma = substr(sha1($archivo->archivo.'|'.File::size($rutaOriginal).'|'.File::lastModified($rutaOriginal)), 0, 12);
        $rutaRelativa = 'cms-variants/'.$archivo->cms_multimedia_id.'/'.$firma.'-'.$ancho.'.'.$formato;
        $rutaVariante = Storage::disk('local')->path($rutaRelativa);
        if (File::exists($rutaVariante)) {
            return $rutaVariante;
        }

        $contenido = @File::get($rutaOriginal);
        $origen = $contenido ? @imagecreatefromstring($contenido) : false;
        if (! $origen) {
            return null;
        }

        $anchoOriginal = imagesx($origen);
        $altoOriginal = imagesy($origen);
        $anchoFinal = min($ancho, $anchoOriginal);
        $altoFinal = max(1, (int) round($altoOriginal * ($anchoFinal / $anchoOriginal)));
        $destino = imagecreatetruecolor($anchoFinal, $altoFinal);
        if (! $destino) {
            imagedestroy($origen);

            return null;
        }

        imagealphablending($destino, false);
        imagesavealpha($destino, true);
        $transparente = imagecolorallocatealpha($destino, 0, 0, 0, 127);
        imagefilledrectangle($destino, 0, 0, $anchoFinal, $altoFinal, $transparente);
        imagecopyresampled($destino, $origen, 0, 0, 0, 0, $anchoFinal, $altoFinal, $anchoOriginal, $altoOriginal);

        File::ensureDirectoryExists(dirname($rutaVariante));
        $guardado = $formato === 'avif'
            ? @imageavif($destino, $rutaVariante, 55, 7)
            : @imagewebp($destino, $rutaVariante, 78);

        imagedestroy($origen);
        imagedestroy($destino);

        return $guardado ? $rutaVariante : null;
    }
}
