<?php

namespace Tests\Feature;

use App\Enums\TipoRespaldo;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RespaldarArchivosTest extends TestCase
{
    use RefreshDatabase;

    private const URL_TOKEN = 'https://login.microsoftonline.com/tenant-demo/oauth2/v2.0/token';

    private const URL_SUBIDA = 'https://graph.microsoft.com/v1.0/sites/sitio-demo/drive/root:/Respaldos%20LogiCoffee/archivos-2026-10-06_111500.tar.gz:/content';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.sharepoint', [
            'tenant_id' => 'tenant-demo',
            'client_id' => 'cliente-demo',
            'client_secret' => 'secreto-demo',
            'site_id' => 'sitio-demo',
            'carpeta' => 'Respaldos LogiCoffee',
            'dias_locales' => 7,
        ]);
    }

    public function test_comprime_las_imagenes_del_catalogo_y_las_sube_a_sharepoint(): void
    {
        $this->travelTo('2026-10-06 11:15:00');
        Storage::fake('local');
        $this->fingirTar();
        Http::preventStrayRequests();
        Http::fake([
            self::URL_TOKEN => Http::response(['access_token' => 'token-demo']),
            self::URL_SUBIDA => Http::response(['webUrl' => 'https://utp.sharepoint.com/archivos.tar.gz'], 201),
        ]);

        $this->artisan('respaldo:archivos')
            ->expectsOutputToContain('Archivos comprimidos: respaldos/archivos-2026-10-06_111500.tar.gz')
            ->expectsOutputToContain('Subido a SharePoint: https://utp.sharepoint.com/archivos.tar.gz')
            ->assertSuccessful();

        Process::assertRan(fn (PendingProcess $proceso) => $proceso->command[0] === 'tar'
            && $proceso->command[4] === storage_path('app')
            && $proceso->command[5] === 'public');
        Http::assertSent(fn (Request $peticion) => $peticion->url() === self::URL_SUBIDA);
        $this->assertDatabaseHas('respaldos', [
            'tipo' => TipoRespaldo::Archivos->value,
            'archivo' => 'respaldos/archivos-2026-10-06_111500.tar.gz',
            'destino' => 'https://utp.sharepoint.com/archivos.tar.gz',
            'exitoso' => true,
        ]);
    }

    public function test_registra_el_fallo_y_no_sube_nada_cuando_tar_falla(): void
    {
        Storage::fake('local');
        Process::fake(['*' => Process::result(errorOutput: 'tar: public: Cannot open: Permission denied', exitCode: 2)]);
        Http::fake();

        $this->artisan('respaldo:archivos')
            ->expectsOutputToContain('No se pudo comprimir storage/app/public: tar: public: Cannot open: Permission denied')
            ->assertFailed();

        Http::assertNothingSent();
        $this->assertDatabaseHas('respaldos', [
            'tipo' => TipoRespaldo::Archivos->value,
            'exitoso' => false,
            'detalle' => 'Falló tar: tar: public: Cannot open: Permission denied',
        ]);
    }

    public function test_el_respaldo_de_archivos_esta_programado_todos_los_dias_a_las_11_15_hora_de_lima(): void
    {
        $this->app->make(Kernel::class)->bootstrap();

        $evento = collect($this->app->make(Schedule::class)->events())
            ->first(fn ($evento) => str_contains((string) $evento->command, 'respaldo:archivos'));

        $this->assertNotNull($evento, 'El comando respaldo:archivos no está programado.');
        $this->assertSame('15 11 * * *', $evento->expression);
        $this->assertSame('America/Lima', $evento->timezone);
    }

    /** Simula tar: crea el comprimido en la ruta indicada después de -czf. */
    private function fingirTar(): void
    {
        Process::fake(function (PendingProcess $proceso) {
            file_put_contents($proceso->command[2], 'imagenes comprimidas');

            return Process::result();
        });
    }
}
