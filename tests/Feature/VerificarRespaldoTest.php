<?php

namespace Tests\Feature;

use App\Models\Respaldo;
use App\Support\ServidorMysql;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\TestCase;

class VerificarRespaldoTest extends TestCase
{
    use RefreshDatabase;

    private const FILAS_ESENCIALES = ['migrations' => 17, 'users' => 7, 'productos' => 5, 'lotes' => 9, 'pedidos' => 9, 'pedido_lineas' => 17];

    public function test_restaura_el_ultimo_volcado_disponible_en_una_base_temporal_y_lo_marca_verificado(): void
    {
        $this->freezeTime();
        Storage::fake('local');
        Storage::disk('local')->put('respaldos/logicoffee-2026-10-05_110000.sql.gz', 'volcado');
        $disponible = Respaldo::factory()->create(['archivo' => 'respaldos/logicoffee-2026-10-05_110000.sql.gz', 'bytes' => 6144]);
        Respaldo::factory()->create(['archivo' => 'respaldos/logicoffee-2026-10-06_110000.sql.gz']);
        Respaldo::factory()->fallido()->create(['archivo' => 'respaldos/logicoffee-2026-10-07_110000.sql.gz']);

        $this->mock(ServidorMysql::class, function (MockInterface $servidor) {
            $servidor->shouldReceive('restaurarVolcado')->once()
                ->with(Storage::disk('local')->path('respaldos/logicoffee-2026-10-05_110000.sql.gz'), 'verificacion_respaldo');
            $servidor->shouldReceive('filasPorTabla')->with('verificacion_respaldo')->once()->andReturn(self::FILAS_ESENCIALES);
            $servidor->shouldReceive('filasPorTabla')->with(config('database.connections.respaldos.database'))->once()->andReturn(self::FILAS_ESENCIALES);
            $servidor->shouldReceive('eliminarBase')->with('verificacion_respaldo')->once();
        });

        $this->artisan('respaldo:verificar')
            ->expectsOutputToContain('Verificando respaldos/logicoffee-2026-10-05_110000.sql.gz')
            ->expectsOutputToContain('Restauración de prueba correcta')
            ->assertSuccessful();

        $disponible->refresh();
        $this->assertSame(now()->toDateTimeString(), $disponible->verificado_en->toDateTimeString());
        $this->assertStringContainsString('6 tablas, 64 filas (6 KB)', $disponible->detalle);
    }

    public function test_falla_y_no_marca_verificado_cuando_al_volcado_le_falta_una_tabla_esencial(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('respaldos/logicoffee-2026-10-06_110000.sql.gz', 'volcado');
        $respaldo = Respaldo::factory()->create(['archivo' => 'respaldos/logicoffee-2026-10-06_110000.sql.gz']);
        $sinPedidos = array_diff_key(self::FILAS_ESENCIALES, ['pedidos' => 0]);

        $this->mock(ServidorMysql::class, function (MockInterface $servidor) use ($sinPedidos) {
            $servidor->shouldReceive('restaurarVolcado')->once();
            $servidor->shouldReceive('filasPorTabla')->twice()->andReturn($sinPedidos, self::FILAS_ESENCIALES);
            $servidor->shouldReceive('eliminarBase')->with('verificacion_respaldo')->once();
        });

        $this->artisan('respaldo:verificar')
            ->expectsOutputToContain('Faltan tablas esenciales: pedidos')
            ->assertFailed();

        $respaldo->refresh();
        $this->assertNull($respaldo->verificado_en);
        $this->assertSame('Verificación fallida: Faltan tablas esenciales: pedidos', $respaldo->detalle);
    }

    public function test_no_restaura_un_volcado_cuya_suma_sha256_no_coincide(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('respaldos/logicoffee-2026-10-06_110000.sql.gz', 'volcado alterado');
        $respaldo = Respaldo::factory()->create([
            'archivo' => 'respaldos/logicoffee-2026-10-06_110000.sql.gz',
            'sha256' => hash('sha256', 'volcado original'),
        ]);
        $this->mock(ServidorMysql::class, function (MockInterface $servidor) {
            $servidor->shouldNotReceive('restaurarVolcado');
            $servidor->shouldReceive('eliminarBase')->once();
        });

        $this->artisan('respaldo:verificar')
            ->expectsOutputToContain('La suma SHA-256 no coincide')
            ->assertFailed();

        $this->assertNull($respaldo->fresh()->verificado_en);
    }

    public function test_falla_cuando_no_hay_ningun_volcado_en_el_disco_local(): void
    {
        Storage::fake('local');
        Respaldo::factory()->create(['archivo' => 'respaldos/logicoffee-2026-10-06_110000.sql.gz']);
        $this->mock(ServidorMysql::class, fn (MockInterface $servidor) => $servidor->shouldNotReceive('restaurarVolcado'));

        $this->artisan('respaldo:verificar')
            ->expectsOutputToContain('No hay un volcado completo disponible en el disco local para verificar.')
            ->assertFailed();
    }

    public function test_la_verificacion_esta_programada_todos_los_dias_a_las_11_30_hora_de_lima(): void
    {
        $this->app->make(Kernel::class)->bootstrap();

        $evento = collect($this->app->make(Schedule::class)->events())
            ->first(fn ($evento) => str_contains((string) $evento->command, 'respaldo:verificar'));

        $this->assertNotNull($evento, 'El comando respaldo:verificar no está programado.');
        $this->assertSame('30 11 * * *', $evento->expression);
        $this->assertSame('America/Lima', $evento->timezone);
    }
}
