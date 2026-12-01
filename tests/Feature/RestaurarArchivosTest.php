<?php

namespace Tests\Feature;

use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RestaurarArchivosTest extends TestCase
{
    use RefreshDatabase;

    public function test_restaura_desde_el_espejo_la_imagen_borrada_y_confirma_que_cada_producto_tiene_su_foto(): void
    {
        Storage::fake('public');
        Storage::fake('espejo');
        Producto::factory()->create(['imagen' => 'productos/geisha.jpg']);
        Storage::disk('public')->put('productos/tipica.jpg', 'foto actual');
        Storage::disk('espejo')->put('productos/geisha.jpg', 'foto respaldada');
        Storage::disk('espejo')->put('productos/tipica.jpg', 'foto anterior');
        Storage::disk('espejo')->put('.versiones/productos/geisha.jpg.20261127102500', 'versión vieja');

        $this->artisan('respaldo:restaurar-archivos')
            ->expectsOutputToContain('Restaurado: productos/geisha.jpg')
            ->expectsOutputToContain('Todas las imágenes y banners referenciados por los productos existen.')
            ->assertSuccessful();

        $this->assertSame('foto respaldada', Storage::disk('public')->get('productos/geisha.jpg'));
        $this->assertSame('foto actual', Storage::disk('public')->get('productos/tipica.jpg'));
        Storage::disk('public')->assertMissing('.versiones/productos/geisha.jpg.20261127102500');
    }

    public function test_falla_si_un_producto_sigue_sin_imagen_despues_de_restaurar(): void
    {
        Storage::fake('public');
        Storage::fake('espejo');
        Producto::factory()->create(['imagen' => 'productos/perdida.jpg']);

        $this->artisan('respaldo:restaurar-archivos')
            ->expectsOutputToContain('No faltaba ningún archivo.')
            ->expectsOutputToContain('Productos cuya imagen sigue sin archivo: productos/perdida.jpg')
            ->assertFailed();
    }
}
