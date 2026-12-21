<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ControlesDespliegueTest extends TestCase
{
    use DatabaseTransactions;

    public function test_https_obligatorio_conserva_la_ruta_y_consulta(): void
    {
        config(['app.force_https' => true]);
        $this->get('http://localhost/inicio?origen=web')
            ->assertStatus(308)
            ->assertHeader('Location', 'https://localhost/inicio?origen=web');
        $this->get('https://localhost/')->assertOk()->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_las_dos_consultas_iniciales_de_angular_responden(): void
    {
        $this->getJson('/api/pagina-publica')->assertOk();
        $this->getJson('/api/configuracion/empresa')->assertOk()
            ->assertJsonStructure(['nombre_empresa', 'logo_url']);
    }

    public function test_catalogos_no_crean_ni_reemplazan_usuarios(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseCount('usuarios', 0);
        $this->assertSame([1, 2, 3, 5, 6], DB::table('pedido_estados')->orderBy('estado_id')->pluck('estado_id')->all());
        $this->assertDatabaseHas('pedido_estados', ['estado_id' => 1, 'nombre' => 'PENDIENTE']);
        $this->assertDatabaseHas('pedido_estados', ['estado_id' => 2, 'nombre' => 'ENTREGADO']);
        $this->assertDatabaseHas('roles', ['rol_id' => 1, 'nombre' => 'ADMINISTRADOR']);

        $inicial = 'Qa!7'.bin2hex(random_bytes(12));
        $this->artisan('admin:crear-inicial')
            ->expectsQuestion('Usuario', 'adminqa')
            ->expectsQuestion('Nombres', 'Prueba')
            ->expectsQuestion('Apellidos', 'Inicial')
            ->expectsQuestion('Correo de acceso', 'qa@example.test')
            ->expectsQuestion('Contraseña', $inicial)
            ->expectsQuestion('Repetir contraseña', $inicial)
            ->assertSuccessful();

        $this->seed(DatabaseSeeder::class);
        $this->artisan('admin:crear-inicial')->assertFailed();
        $admin = User::sole();
        $this->assertTrue(Hash::check($inicial, $admin->getAuthPassword()));
        $this->assertSame(1, $admin->rol_id);
    }

    public function test_cambio_de_clave_cierra_las_otras_sesiones(): void
    {
        $anterior = 'Qa!7'.bin2hex(random_bytes(12));
        $nueva = 'Qa!9'.bin2hex(random_bytes(12));
        $cuenta = User::create([
            'rol_id' => 2, 'roles_permitidos' => [2], 'activo' => true,
            'usuario' => 'prueba_cambio', 'nombres' => 'Prueba', 'apellidos' => 'Cambio',
            'email' => 'cambio@example.test', 'password_hash' => Hash::make($anterior),
        ]);
        $actual = $cuenta->createToken('actual', ['role:vendor']);
        $otra = $cuenta->createToken('otra', ['role:vendor']);
        $this->withToken($actual->plainTextToken)->putJson('/api/auth/change-password', [
            'current_password' => $anterior, 'password' => $nueva, 'password_confirmation' => $nueva,
        ])->assertOk();
        $this->assertTrue(Hash::check($nueva, $cuenta->fresh()->getAuthPassword()));
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $actual->accessToken->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $otra->accessToken->id]);
    }
}
