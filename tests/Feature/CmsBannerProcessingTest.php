<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\CmsPaginaPublicaController;
use App\Http\Controllers\Api\PaginaPublicaController;
use ReflectionMethod;
use Tests\TestCase;

class CmsBannerProcessingTest extends TestCase
{
    public function test_inicio_image_is_empty_by_default_and_keeps_its_original_dimensions(): void
    {
        $this->assertSame('', (new PaginaPublicaController())->contenido()['imagen_inicio_url']);

        $metodo = new ReflectionMethod(CmsPaginaPublicaController::class, 'dimensionesPerfil');
        $this->assertNull($metodo->invoke(new CmsPaginaPublicaController(), 'imagen_inicio'));
    }

    public function test_banner_with_correct_ratio_fills_the_canvas_without_transparent_margins(): void
    {
        $origen = tempnam(sys_get_temp_dir(), 'banner-origen-');
        $destino = tempnam(sys_get_temp_dir(), 'banner-destino-');

        try {
            $imagen = imagecreatetruecolor(1600, 420);
            $verde = imagecolorallocate($imagen, 0, 128, 0);
            imagefilledrectangle($imagen, 0, 0, 1599, 419, $verde);
            imagepng($imagen, $origen);
            imagedestroy($imagen);

            $metodo = new ReflectionMethod(CmsPaginaPublicaController::class, 'guardarImagenContenida');
            $guardada = $metodo->invoke(
                new CmsPaginaPublicaController(),
                $origen,
                'image/png',
                $destino,
                1600,
                420,
                0
            );

            $this->assertTrue($guardada);
            $resultado = imagecreatefromwebp($destino);
            $this->assertSame(1600, imagesx($resultado));
            $this->assertSame(420, imagesy($resultado));

            foreach ([[0, 0], [1599, 0], [0, 419], [1599, 419]] as [$x, $y]) {
                $alpha = (imagecolorat($resultado, $x, $y) >> 24) & 127;
                $this->assertSame(0, $alpha, "La esquina {$x},{$y} no debe ser transparente.");
            }

            imagedestroy($resultado);
        } finally {
            @unlink($origen);
            @unlink($destino);
        }
    }
}
