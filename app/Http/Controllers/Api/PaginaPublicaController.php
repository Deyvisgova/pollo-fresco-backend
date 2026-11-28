<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PaginaPublicaController extends Controller
{
    public function mostrar()
    {
        $contenido = $this->contenido();

        if (Schema::hasTable('cms_contenidos')) {
            $registro = DB::table('cms_contenidos')->where('clave', 'pagina_publica')->first();
            if ($registro?->contenido_publicado) {
                $contenido = array_merge($contenido, json_decode($registro->contenido_publicado, true) ?: []);
            }
            $contenido['ofertas'] = $this->ofertasPublicas();
            $contenido['productos_catalogo'] = $this->productosPublicos();
        }

        return response()->json($contenido);
    }

    public function contenido(): array
    {
        $base = [
            'titulo_portada' => 'Pollo fresco, directo del mercado a tu cocina',
            'descripcion_portada' => 'Seleccionamos cada producto para asegurar calidad, sabor y atencion confiable para familias y negocios.',
            'slides' => [
                ['titulo' => 'Pollo entero', 'resumen' => 'Frescura diaria lista para tu cocina.', 'detalle' => 'Seleccionado y preparado para hogares y negocios.', 'imagen_url' => 'assets/images/carusel/carousel-2.svg'],
                ['titulo' => 'Cortes premium', 'resumen' => 'Cortes limpios y listos para preparar.', 'detalle' => 'Atencion cuidadosa y presentaciones para cada necesidad.', 'imagen_url' => 'assets/images/carusel/carousel-1.svg'],
                ['titulo' => 'Atencion mayorista', 'resumen' => 'Abastecimiento coordinado para tu negocio.', 'detalle' => 'Pedidos y entregas planificadas con puntualidad.', 'imagen_url' => 'assets/images/carusel/carousel-3.svg'],
            ],
            'banner_nosotros_url' => 'assets/images/banners-paginas/nosotros.svg',
            'banner_productos_url' => 'assets/images/banners-paginas/productos.svg',
            'banner_clientes_url' => 'assets/images/banners-paginas/clientes.svg',
            'banner_contacto_url' => 'assets/images/banners-paginas/contacto.svg',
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
                $fila['imagen_url'] = $oferta->imagen_id ? url('/api/pagina-publica/multimedia/' . $oferta->imagen_id) : null;
                return $fila;
            })->all();
    }

    private function productosPublicos(): array
    {
        if (! Schema::hasTable('cms_productos_publicos')) {
            return [];
        }

        return DB::table('cms_productos_publicos as cp')
            ->join('productos as p', 'p.producto_id', '=', 'cp.producto_id')
            ->leftJoin('cms_multimedia as m', 'm.cms_multimedia_id', '=', 'cp.cms_multimedia_id')
            ->where('cp.visible', true)->where('p.activo', true)
            ->orderBy('cp.orden')->select('cp.*', 'p.nombre', 'p.grupo_venta', 'm.cms_multimedia_id as imagen_id')
            ->get()->map(function ($producto) {
                $fila = (array) $producto;
                $fila['imagen_url'] = $producto->imagen_id ? url('/api/pagina-publica/multimedia/' . $producto->imagen_id) : null;
                return $fila;
            })->all();
    }
}
