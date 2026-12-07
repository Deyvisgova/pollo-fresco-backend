<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PaginaPublicaController extends Controller
{
    public function mostrar()
    {
        $contenido = Cache::remember('pagina-publica:contenido:v1', now()->addSeconds(60), function () {
            return $this->contenidoPublicado();
        });

        return response()->json($contenido);
    }

    private function contenidoPublicado(): array
    {
        $contenido = $this->contenido();

        if (Schema::hasTable('cms_contenidos')) {
            $registro = DB::table('cms_contenidos')->where('clave', 'pagina_publica')->first();
            if ($registro?->contenido_publicado) {
                $contenido = array_replace_recursive($contenido, json_decode($registro->contenido_publicado, true) ?: []);
            }
            $contenido['ofertas'] = $this->ofertasPublicas();
            $contenido['productos_catalogo'] = $this->productosPublicos();
        }

        foreach (['nosotros', 'productos', 'ofertas', 'clientes', 'contacto'] as $pagina) {
            $campo = 'banner_'.$pagina.'_url';
            if (str_starts_with((string) ($contenido[$campo] ?? ''), 'assets/images/banners-paginas/')) {
                $contenido[$campo] = '';
            }
        }

        return $contenido;
    }

    public function contenido(): array
    {
        $base = [
            'titulo_portada' => 'Pollo fresco, directo del mercado a tu cocina',
            'imagen_inicio_url' => '',
            'descripcion_portada' => 'Seleccionamos cada producto para asegurar calidad, sabor y atencion confiable para familias y negocios.',
            'inicio_bloques' => [
                'confianza' => [
                    ['titulo' => 'Atención diaria', 'detalle' => 'Lunes a Domingo'],
                    ['titulo' => 'Selección cuidada', 'detalle' => 'Productos revisados'],
                    ['titulo' => 'Entrega coordinada', 'detalle' => 'Hogar y negocio'],
                    ['titulo' => 'Respuesta directa', 'detalle' => 'Consulta por WhatsApp'],
                ],
                'presentacion' => [
                    'etiqueta' => 'Comprar bien empieza aquí',
                    'texto_apoyo' => 'Te ayudamos a elegir la presentación y cantidad adecuada, con información clara antes de confirmar tu pedido.',
                    'nota_superior' => 'Compra con confianza',
                    'nota_principal' => 'Atención clara y cercana',
                ],
                'catalogo' => [
                    'etiqueta' => 'Nuestro catálogo',
                    'titulo' => 'Tres líneas, una compra más simple',
                    'descripcion' => 'Encuentra rápidamente lo que necesitas y consulta la disponibilidad del día.',
                    'lineas' => [
                        ['etiqueta' => '01 / Frescos', 'titulo' => 'Pollo y gallina', 'descripcion' => 'Cortes y presentaciones para la cocina diaria o el abastecimiento de tu negocio.'],
                        ['etiqueta' => '02 / Prácticos', 'titulo' => 'Congelados', 'descripcion' => 'Opciones seleccionadas y listas para organizar mejor cada preparación.'],
                        ['etiqueta' => '03 / Esenciales', 'titulo' => 'Huevos', 'descripcion' => 'Presentaciones para hogares, tiendas y negocios según tu necesidad.'],
                    ],
                ],
                'proceso' => [
                    'etiqueta' => 'A tu ritmo', 'titulo' => 'Menos vueltas. Más claridad.',
                    'descripcion' => 'Pregunta, elige y coordina. Nuestro proceso está pensado para que sepas qué sigue en cada momento.',
                    'pasos' => [
                        ['titulo' => 'Explora', 'descripcion' => 'Revisa las líneas disponibles sin perderte entre opciones.'],
                        ['titulo' => 'Confirma', 'descripcion' => 'Consulta precio, cantidad y presentación por un canal directo.'],
                        ['titulo' => 'Coordina', 'descripcion' => 'Define el recojo o la entrega de manera sencilla.'],
                    ],
                ],
                'razones' => [
                    'etiqueta' => 'Servicio que acompaña', 'titulo' => 'Lo importante no es solo qué compras, sino cómo te atendemos.',
                    'items' => [
                        ['titulo' => 'Selección diaria', 'descripcion' => 'Cuidamos la presentación de los productos antes de preparar tu pedido.'],
                        ['titulo' => 'Cantidades claras', 'descripcion' => 'Coordinamos contigo la presentación adecuada para evitar confusiones.'],
                        ['titulo' => 'Atención cercana', 'descripcion' => 'Resolvemos tus dudas antes de que tomes una decisión.'],
                    ],
                ],
                'cierre' => ['etiqueta' => '¿Listo para elegir?', 'titulo' => 'Tu próximo pedido empieza con un mensaje.'],
            ],
            'slides' => [
                ['titulo' => 'Pollo entero', 'resumen' => 'Frescura diaria lista para tu cocina.', 'detalle' => 'Seleccionado y preparado para hogares y negocios.', 'imagen_url' => 'assets/images/carusel/carousel-2.svg'],
                ['titulo' => 'Cortes premium', 'resumen' => 'Cortes limpios y listos para preparar.', 'detalle' => 'Atencion cuidadosa y presentaciones para cada necesidad.', 'imagen_url' => 'assets/images/carusel/carousel-1.svg'],
                ['titulo' => 'Atencion mayorista', 'resumen' => 'Abastecimiento coordinado para tu negocio.', 'detalle' => 'Pedidos y entregas planificadas con puntualidad.', 'imagen_url' => 'assets/images/carusel/carousel-3.svg'],
            ],
            'banner_nosotros_url' => '',
            'banner_productos_url' => '',
            'banner_ofertas_url' => '',
            'banner_clientes_url' => '',
            'banner_contacto_url' => '',
            'titulo_nosotros' => 'Tradicion de Pollo Fresco en el mercado Ayaymama',
            'descripcion_nosotros' => 'Somos un equipo familiar que abastece hogares, restaurantes y pollerias con productos frescos y atencion cercana.',
            'mision' => 'Ofrecer productos de confianza con atencion cercana y precios transparentes.',
            'vision' => 'Ser la opcion favorita del mercado Ayaymama por nuestra calidad diaria.',
            'valores' => 'Honestidad, higiene, puntualidad y compromiso.',
            'titulo_productos' => 'Productos frescos y listos para vender',
            'descripcion_productos' => 'Seleccionamos y preparamos cada pedido con cuidado.',
            'titulo_clientes' => 'Clientes que confian en nosotros',
            'descripcion_clientes' => 'Negocios y familias que valoran nuestra calidad y puntualidad.',
            'titulo_contacto' => 'Contactanos en el mercado Ayaymama',
            'descripcion_contacto' => 'Coordinemos tu pedido diario o mayorista. Respondemos rapido por WhatsApp.',
            'descripcion_footer' => 'Productos frescos con atencion diaria y entregas coordinadas.',
            'testimonios' => [
                ['autor' => 'Polleria Don Lucho', 'texto' => 'Siempre encuentro productos frescos y el pedido llega puntual.'],
                ['autor' => 'Restaurante La Parra', 'texto' => 'Buena atencion y precios claros, ideal para mi negocio.'],
                ['autor' => 'Familia Ramos', 'texto' => 'Compramos cada semana y recibimos una excelente atencion.'],
            ],
            'logos_clientes' => [
                ['nombre' => 'Polleria Don Lucho', 'imagen_url' => '', 'enlace' => ''],
                ['nombre' => 'Restaurante La Parra', 'imagen_url' => '', 'enlace' => ''],
            ],
            'direccion' => 'Mercado Ayaymama - Pollo Fresco',
            'horario' => 'Lunes a Domingo 6:00 - 19:00',
            'telefono' => '+51 965 432 100',
            'whatsapp' => '51965432100',
            'correo' => 'ventas@pollofresco.pe',
            'facebook_url' => '',
            'instagram_url' => '',
            'tiktok_url' => '',
            'mostrar_nosotros' => true,
            'mostrar_contacto' => true,
        ];

        return $base;
    }

    private function ofertasPublicas(): array
    {
        if (! Schema::hasTable('cms_ofertas')) {
            return [];
        }

        return DB::table('cms_ofertas as o')
            ->leftJoin('cms_multimedia as m', 'm.cms_multimedia_id', '=', 'o.cms_multimedia_id')
            ->where('o.activa', true)
            ->where(fn ($q) => $q->whereNull('o.inicia_en')->orWhere('o.inicia_en', '<=', now()))
            ->where(fn ($q) => $q->whereNull('o.finaliza_en')->orWhere('o.finaliza_en', '>=', now()))
            ->orderBy('o.orden')->orderByDesc('o.cms_oferta_id')
            ->select('o.*', 'm.cms_multimedia_id as imagen_id')
            ->get()->map(function ($oferta) {
                $fila = (array) $oferta;
                $fila['imagen_url'] = $oferta->imagen_id ? url('/api/pagina-publica/multimedia/'.$oferta->imagen_id) : null;

                return $fila;
            })->all();
    }

    private function productosPublicos(): array
    {
        if (! Schema::hasTable('cms_catalogo_publico')) {
            return [];
        }

        return DB::table('cms_catalogo_publico as cp')
            ->leftJoin('cms_multimedia as m', function ($join) {
                $join->on('m.cms_multimedia_id', '=', 'cp.cms_multimedia_id')->whereNull('m.deleted_at');
            })
            ->where('cp.visible', true)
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
}
