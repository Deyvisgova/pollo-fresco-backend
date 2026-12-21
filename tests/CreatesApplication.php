<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

trait CreatesApplication
{
    /**
     * Creates the application.
     */
    public function createApplication(): Application
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        if ($app->configurationIsCached()) {
            throw new \RuntimeException('No ejecutar pruebas con la configuración cacheada.');
        }

        // No cargar las credenciales de operación desde .env.
        $app->loadEnvironmentFrom('.env.testing');
        $app->make(Kernel::class)->bootstrap();
        $conexion = config('database.connections.mysql');
        if (! $app->environment('testing')
            || config('database.default') !== 'mysql'
            || $conexion['database'] !== 'pollo_fresco_testing'
            || $conexion['host'] !== '127.0.0.1'
            || ! empty($conexion['url']) || ! empty($conexion['unix_socket'])) {
            throw new \RuntimeException('Las pruebas requieren la base local exclusiva pollo_fresco_testing.');
        }
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }

        return $app;
    }
}
