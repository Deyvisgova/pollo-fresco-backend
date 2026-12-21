<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CrearAdministradorInicial extends Command
{
    protected $signature = 'admin:crear-inicial';
    protected $description = 'Crea el primer administrador de una instalación sin usuarios';

    public function handle(): int
    {
        if (! $this->input->isInteractive() || User::query()->exists()) {
            $this->error('Se requiere una consola interactiva y una instalación sin usuarios.');

            return self::FAILURE;
        }

        $validador = Validator::make([
            'usuario' => $this->ask('Usuario'),
            'nombres' => $this->ask('Nombres'),
            'apellidos' => $this->ask('Apellidos'),
            'email' => $this->ask('Correo de acceso'),
            'password' => $this->secret('Contraseña', false),
            'password_confirmation' => $this->secret('Repetir contraseña', false),
        ], [
            'usuario' => ['required', 'alpha_dash:ascii', 'max:40'],
            'nombres' => ['required', 'string', 'max:60'],
            'apellidos' => ['required', 'string', 'max:60'],
            'email' => ['required', 'email', 'max:100'],
            'password' => ['required', 'confirmed', 'max:72', Password::min(12)->mixedCase()->numbers()->symbols()],
        ]);
        if ($validador->fails()) {
            $this->error('Verifica los datos y la confirmación. Usa 12 caracteres como mínimo, mayúsculas, minúsculas, números y símbolos.');

            return self::FAILURE;
        }

        $datos = $validador->validated();
        $hash = Hash::make($datos['password']);
        unset($datos['password']);
        $creado = DB::transaction(function () use ($datos, $hash) {
            $rol = DB::table('roles')->where('rol_id', 1)->lockForUpdate()->first();
            if (! $rol || User::query()->exists()) {
                return false;
            }
            User::create($datos + ['rol_id' => 1, 'roles_permitidos' => [1], 'activo' => true, 'password_hash' => $hash]);

            return true;
        });

        if (! $creado) {
            $this->error('No se creó la cuenta. Revisa la instalación y los roles.');

            return self::FAILURE;
        }
        $this->info('Administrador creado. Verifica que pueda recibir el código por correo.');

        return self::SUCCESS;
    }
}
