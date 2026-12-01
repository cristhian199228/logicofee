<?php

namespace Tests\Feature;

use App\Enums\TipoRespaldo;
use App\Models\Respaldo;
use App\Support\ServidorMysql;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class RespaldarBinlogsTest extends TestCase
{
    use RefreshDatabase;

    private const URL_TOKEN = 'https://login.microsoftonline.com/tenant-demo/oauth2/v2.0/token';

    private const URL_SUBIDAS = 'https://graph.microsoft.com/v1.0/sites/sitio-demo/drive/root:/Respaldos%20LogiCoffee/';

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

    public function test_sube_los_binlogs_cerrados_y_deja_el_que_el_primario_esta_escribiendo(): void
    {
        Storage::fake('local');
        $disco = Storage::disk('local');
        $disco->put('respaldos/binlogs/uuid-actual/mysql-bin.000001', 'cerrado');
        $disco->put('respaldos/binlogs/uuid-actual/mysql-bin.000002', 'abierto');
        $disco->put('respaldos/binlogs/uuid-anterior/mysql-bin.000007', 'primario anterior');
        $this->fingirPrimario('uuid-actual');
        $this->fingirGzip();
        Http::preventStrayRequests();
        Http::fake([
            self::URL_TOKEN => Http::response(['access_token' => 'token-demo']),
            self::URL_SUBIDAS.'*' => Http::response(['webUrl' => 'https://utp.sharepoint.com/binlog.gz'], 201),
        ]);

        $this->artisan('respaldo:binlogs')
            ->expectsOutputToContain('Binlog respaldado: respaldos/binlogs/uuid-actual/mysql-bin.000001')
            ->expectsOutputToContain('Binlog respaldado: respaldos/binlogs/uuid-anterior/mysql-bin.000007')
            ->assertSuccessful();

        Http::assertSent(fn (Request $peticion) => $peticion->url() === self::URL_SUBIDAS.'binlog-uuid-actual-mysql-bin.000001.gz:/content');
        Http::assertSent(fn (Request $peticion) => $peticion->url() === self::URL_SUBIDAS.'binlog-uuid-anterior-mysql-bin.000007.gz:/content');
        Http::assertNotSent(fn (Request $peticion) => str_contains($peticion->url(), 'mysql-bin.000002'));

        $this->assertEqualsCanonicalizing(
            ['respaldos/binlogs/uuid-actual/mysql-bin.000001', 'respaldos/binlogs/uuid-anterior/mysql-bin.000007'],
            Respaldo::query()->exitosos(TipoRespaldo::Incremental)->whereNotNull('destino')->pluck('archivo')->all(),
        );
        $disco->assertExists('respaldos/binlogs/uuid-actual/mysql-bin.000001');
        $disco->assertMissing('respaldos/binlogs/uuid-actual/mysql-bin.000001.gz');
    }

    public function test_no_vuelve_a_subir_un_binlog_que_ya_tiene_copia_en_sharepoint(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('respaldos/binlogs/uuid-actual/mysql-bin.000001', 'cerrado');
        Storage::disk('local')->put('respaldos/binlogs/uuid-actual/mysql-bin.000002', 'abierto');
        Respaldo::factory()->incremental('respaldos/binlogs/uuid-actual/mysql-bin.000001')->create(['destino' => 'https://utp.sharepoint.com/binlog.gz']);
        $this->fingirPrimario('uuid-actual');
        Process::fake();
        Http::preventStrayRequests();
        Http::fake();

        $this->artisan('respaldo:binlogs')
            ->expectsOutputToContain('No hay binlogs cerrados pendientes de respaldo.')
            ->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(1, Respaldo::count());
    }

    public function test_sin_credenciales_de_sharepoint_anota_los_binlogs_como_copia_local(): void
    {
        config()->set('services.sharepoint.site_id', '');
        Storage::fake('local');
        Storage::disk('local')->put('respaldos/binlogs/uuid-actual/mysql-bin.000001', 'cerrado');
        Storage::disk('local')->put('respaldos/binlogs/uuid-actual/mysql-bin.000002', 'abierto');
        $this->fingirPrimario('uuid-actual');
        Process::fake();
        Http::preventStrayRequests();
        Http::fake();

        $this->artisan('respaldo:binlogs')
            ->expectsOutputToContain('SharePoint no está configurado')
            ->assertSuccessful();

        Http::assertNothingSent();
        $respaldo = Respaldo::sole();
        $this->assertSame('respaldos/binlogs/uuid-actual/mysql-bin.000001', $respaldo->archivo);
        $this->assertTrue($respaldo->exitoso);
        $this->assertNull($respaldo->destino);
        $this->assertSame('Solo copia local: SharePoint sin configurar.', $respaldo->detalle);
    }

    public function test_registra_el_fallo_cuando_el_primario_no_responde(): void
    {
        Storage::fake('local');
        $this->mock(ServidorMysql::class, function (MockInterface $servidor) {
            $servidor->shouldReceive('rotarBinlog')->once()->andThrow(new RuntimeException('Connection refused'));
        });
        Http::fake();

        $this->artisan('respaldo:binlogs')
            ->expectsOutputToContain('No se pudo rotar el binlog del primario: Connection refused')
            ->assertFailed();

        Http::assertNothingSent();
        $this->assertDatabaseHas('respaldos', [
            'tipo' => TipoRespaldo::Incremental->value,
            'exitoso' => false,
            'detalle' => 'No se pudo rotar el binlog: Connection refused',
        ]);
    }

    public function test_registra_el_fallo_cuando_sharepoint_rechaza_un_binlog(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('respaldos/binlogs/uuid-actual/mysql-bin.000001', 'cerrado');
        Storage::disk('local')->put('respaldos/binlogs/uuid-actual/mysql-bin.000002', 'abierto');
        $this->fingirPrimario('uuid-actual');
        $this->fingirGzip();
        Http::preventStrayRequests();
        Http::fake([
            self::URL_TOKEN => Http::response(['access_token' => 'token-demo']),
            self::URL_SUBIDAS.'*' => Http::response(['error' => 'Access denied'], 403),
        ]);

        $this->artisan('respaldo:binlogs')
            ->expectsOutputToContain('No se pudo subir respaldos/binlogs/uuid-actual/mysql-bin.000001')
            ->assertFailed();

        $respaldo = Respaldo::sole();
        $this->assertFalse($respaldo->exitoso);
        $this->assertStringStartsWith('No se subió a SharePoint: SharePoint rechazó la subida: HTTP 403', $respaldo->detalle);
    }

    public function test_el_respaldo_incremental_esta_programado_cada_5_minutos(): void
    {
        $this->app->make(Kernel::class)->bootstrap();

        $evento = collect($this->app->make(Schedule::class)->events())
            ->first(fn ($evento) => str_contains((string) $evento->command, 'respaldo:binlogs'));

        $this->assertNotNull($evento, 'El comando respaldo:binlogs no está programado.');
        $this->assertSame('*/5 * * * *', $evento->expression);
        $this->assertSame('America/Lima', $evento->timezone);
    }

    private function fingirPrimario(string $identificador): void
    {
        $this->mock(ServidorMysql::class, function (MockInterface $servidor) use ($identificador) {
            $servidor->shouldReceive('rotarBinlog')->once();
            $servidor->shouldReceive('identificador')->once()->andReturn($identificador);
        });
    }

    /** Simula "gzip -k -f <ruta>": crea la copia comprimida junto al original. */
    private function fingirGzip(): void
    {
        Process::fake(function (PendingProcess $proceso) {
            file_put_contents(end($proceso->command).'.gz', 'binlog comprimido');

            return Process::result();
        });
    }
}
