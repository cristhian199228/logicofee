<?php

namespace Tests\Feature;

use App\Enums\TipoRespaldo;
use App\Models\Respaldo;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SincronizarArchivosTest extends TestCase
{
    use RefreshDatabase;

    public function test_copia_las_imagenes_nuevas_y_guarda_la_version_anterior_de_las_modificadas(): void
    {
        $this->travelTo('2026-11-27 10:25:00');
        Storage::fake('public');
        Storage::fake('espejo');
        $origen = Storage::disk('public');
        $espejo = Storage::disk('espejo');
        $origen->put('productos/geisha.jpg', 'foto nueva');
        $origen->put('productos/tipica.jpg', 'foto editada por marketing');
        $espejo->put('productos/tipica.jpg', 'foto original');
        touch($espejo->path('productos/tipica.jpg'), now()->subHour()->getTimestamp());
        $espejo->put('productos/borrada.jpg', 'foto que ya no está en el origen');

        $this->artisan('respaldo:sincronizar-archivos')
            ->expectsOutputToContain('1 archivo(s) nuevo(s) y 1 actualizado(s) copiados al espejo.')
            ->assertSuccessful();

        $this->assertSame('foto nueva', $espejo->get('productos/geisha.jpg'));
        $this->assertSame('foto editada por marketing', $espejo->get('productos/tipica.jpg'));
        $this->assertSame('foto original', $espejo->get('.versiones/productos/tipica.jpg.20261127102500'));
        $espejo->assertExists('productos/borrada.jpg');
        $this->assertDatabaseHas('respaldos', ['tipo' => TipoRespaldo::Sincronizacion->value, 'exitoso' => true]);
    }

    public function test_no_registra_nada_cuando_el_espejo_ya_esta_al_dia(): void
    {
        Storage::fake('public');
        Storage::fake('espejo');
        Storage::disk('public')->put('productos/geisha.jpg', 'foto');
        Storage::disk('espejo')->put('productos/geisha.jpg', 'foto');

        $this->artisan('respaldo:sincronizar-archivos')
            ->expectsOutputToContain('El espejo ya está al día.')
            ->assertSuccessful();

        $this->assertSame(0, Respaldo::count());
    }

    public function test_la_sincronizacion_esta_programada_cada_5_minutos(): void
    {
        $this->app->make(Kernel::class)->bootstrap();

        $evento = collect($this->app->make(Schedule::class)->events())
            ->first(fn ($evento) => str_contains((string) $evento->command, 'respaldo:sincronizar-archivos'));

        $this->assertNotNull($evento, 'El comando respaldo:sincronizar-archivos no está programado.');
        $this->assertSame('*/5 * * * *', $evento->expression);
    }
}
