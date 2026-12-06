<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use App\Http\Controllers\Api\CmsPaginaPublicaController;
use ReflectionMethod;
use Tests\TestCase;

class CmsCatalogoPublicoTest extends TestCase
{
    use DatabaseTransactions;

    public function test_product_photo_profile_remains_900_by_650(): void
    {
        $method = new ReflectionMethod(CmsPaginaPublicaController::class, 'dimensionesPerfil');
        $this->assertSame([900, 650], $method->invoke(new CmsPaginaPublicaController(), 'producto'));
    }

    public function test_public_page_reads_visible_catalog_rows_without_internal_products_table(): void
    {
        DB::table('cms_catalogo_publico')->insert([
            ['nombre' => 'Carne de chancho', 'categoria' => 'Carnes', 'precio_referencia' => 22.50, 'descripcion' => 'Corte fresco', 'cms_multimedia_id' => null, 'visible' => true, 'orden' => 2, 'created_at' => now(), 'updated_at' => now()],
            ['nombre' => 'Producto oculto', 'categoria' => 'Carnes', 'precio_referencia' => null, 'descripcion' => null, 'cms_multimedia_id' => null, 'visible' => false, 'orden' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->getJson('/api/pagina-publica')
            ->assertOk()
            ->assertJsonFragment(['nombre' => 'Carne de chancho', 'categoria' => 'Carnes'])
            ->assertJsonMissing(['nombre' => 'Producto oculto']);

        $this->assertFalse(Schema::hasColumn('cms_catalogo_publico', 'producto_id'));
    }

    public function test_admin_catalog_api_creates_updates_and_deletes_independent_entries(): void
    {
        $this->withoutMiddleware();
        $datos = [
            'nombre' => 'Carne de chancho', 'categoria' => 'Carnes', 'precio_referencia' => 22.50,
            'descripcion' => 'Corte fresco', 'cms_multimedia_id' => null, 'visible' => true, 'orden' => 1,
        ];

        $creado = $this->postJson('/api/cms/catalogo-publico', $datos)
            ->assertCreated()
            ->assertJsonPath('producto.nombre', 'Carne de chancho')
            ->assertJsonPath('producto.categoria', 'Carnes');
        $id = $creado->json('producto.cms_catalogo_publico_id');

        $this->getJson('/api/cms/catalogo-publico')
            ->assertOk()
            ->assertJsonFragment(['cms_catalogo_publico_id' => $id, 'nombre' => 'Carne de chancho']);

        $this->putJson("/api/cms/catalogo-publico/{$id}", [...$datos, 'nombre' => 'Cerdo por kilo', 'visible' => false])
            ->assertOk()
            ->assertJsonPath('producto.nombre', 'Cerdo por kilo')
            ->assertJsonPath('producto.visible', false);

        $this->deleteJson("/api/cms/catalogo-publico/{$id}")->assertOk();
        $this->assertDatabaseMissing('cms_catalogo_publico', ['cms_catalogo_publico_id' => $id]);
        $this->assertFalse(Schema::hasColumn('cms_catalogo_publico', 'producto_id'));
    }

    public function test_public_offer_uses_public_catalog_and_cms_does_not_expose_internal_products(): void
    {
        $this->withoutMiddleware();
        $catalogoId = DB::table('cms_catalogo_publico')->insertGetId([
            'nombre' => 'Piedras decorativas', 'categoria' => 'Decoración', 'precio_referencia' => 15,
            'descripcion' => null, 'cms_multimedia_id' => null, 'visible' => true, 'orden' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->postJson('/api/cms/ofertas', [
            'cms_catalogo_publico_id' => $catalogoId, 'titulo' => 'Oferta de piedras',
            'descripcion' => null, 'precio_normal' => 20, 'precio_promocional' => 15,
            'cms_multimedia_id' => null, 'inicia_en' => null, 'finaliza_en' => null,
            'activa' => true, 'orden' => 1,
        ])->assertOk()->assertJsonPath('oferta.cms_catalogo_publico_id', $catalogoId);

        $this->getJson('/api/cms/pagina-publica')
            ->assertOk()
            ->assertJsonMissingPath('productos')
            ->assertJsonFragment(['nombre' => 'Piedras decorativas']);

        $this->getJson('/api/pagina-publica')
            ->assertOk()
            ->assertJsonFragment(['titulo' => 'Oferta de piedras', 'cms_catalogo_publico_id' => $catalogoId]);
    }
}
