<?php

namespace App\Console\Commands;

use App\Enums\TipoRespaldo;
use App\Models\Respaldo;
use App\Support\ServidorMysql;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Throwable;

/**
 * Prueba de restauración: un respaldo que nunca se restauró no es un respaldo.
 * Carga el último volcado completo en una base temporal, comprueba que estén
 * las tablas esenciales, compara filas con la base en producción y mide cuánto
 * tarda (dato real para el RTO). Marca el respaldo como verificado.
 */
#[Signature('respaldo:verificar {archivo? : Volcado .sql.gz en el disco local (por defecto, el último respaldo completo)}')]
#[Description('Restaura un volcado en una base temporal y verifica que sea utilizable.')]
class VerificarRespaldo extends Command
{
    /** Tablas sin las cuales LogiCoffee no puede operar. */
    private const TABLAS_ESENCIALES = ['migrations', 'users', 'productos', 'lotes', 'pedidos', 'pedido_lineas'];

    public function handle(ServidorMysql $servidor): int
    {
        $respaldo = $this->respaldoAVerificar();

        if ($respaldo === null) {
            $this->error('No hay un volcado completo disponible en el disco local para verificar.');

            return self::FAILURE;
        }

        $base = (string) config('database.connections.respaldos.base_verificacion');
        $produccion = (string) config('database.connections.respaldos.database');
        $this->info("Verificando {$respaldo->archivo} en la base temporal {$base}…");

        $ruta = Storage::disk('local')->path($respaldo->archivo);

        if ($respaldo->sha256 !== null && hash_file('sha256', $ruta) !== $respaldo->sha256) {
            return $this->fallar($respaldo, $servidor, $base, 'La suma SHA-256 no coincide: el volcado está dañado o fue alterado.');
        }

        $inicio = microtime(true);

        try {
            $servidor->restaurarVolcado($ruta, $base);
            $restauradas = $servidor->filasPorTabla($base);
            $actuales = $servidor->filasPorTabla($produccion);
        } catch (Throwable $e) {
            return $this->fallar($respaldo, $servidor, $base, 'No se pudo restaurar: '.$e->getMessage());
        }

        $segundos = round(microtime(true) - $inicio, 1);

        $this->table(
            ['Tabla', 'Filas en el respaldo', 'Filas actuales'],
            collect($restauradas)->map(fn (int $filas, string $tabla) => [$tabla, $filas, $actuales[$tabla] ?? '—'])->values()->all(),
        );

        $faltantes = array_diff(self::TABLAS_ESENCIALES, array_keys($restauradas));

        if ($faltantes !== []) {
            return $this->fallar($respaldo, $servidor, $base, 'Faltan tablas esenciales: '.implode(', ', $faltantes));
        }

        $servidor->eliminarBase($base);

        $detalle = sprintf(
            'Restauración de prueba correcta en %s s: %d tablas, %s filas (%s)%s.',
            $segundos,
            count($restauradas),
            Number::format(array_sum($restauradas)),
            Number::fileSize((int) $respaldo->bytes),
            $respaldo->sha256 !== null ? ', integridad SHA-256 verificada' : '',
        );

        $respaldo->update(['verificado_en' => now(), 'detalle' => $detalle]);
        $this->info($detalle);

        return self::SUCCESS;
    }

    private function respaldoAVerificar(): ?Respaldo
    {
        $disco = Storage::disk('local');

        if ($this->argument('archivo') !== null) {
            $archivo = (string) $this->argument('archivo');

            if (! $disco->exists($archivo)) {
                return null;
            }

            return Respaldo::query()->exitosos(TipoRespaldo::Completo)->where('archivo', $archivo)->latest('id')->first()
                ?? new Respaldo(['tipo' => TipoRespaldo::Completo, 'archivo' => $archivo, 'bytes' => $disco->size($archivo), 'exitoso' => true]);
        }

        return Respaldo::query()
            ->exitosos(TipoRespaldo::Completo)
            ->latest('id')
            ->limit(30)
            ->get()
            ->first(fn (Respaldo $respaldo) => $disco->exists($respaldo->archivo));
    }

    private function fallar(Respaldo $respaldo, ServidorMysql $servidor, string $base, string $motivo): int
    {
        Log::error('Falló la verificación del respaldo.', ['archivo' => $respaldo->archivo, 'motivo' => $motivo]);
        $this->error($motivo);

        try {
            $servidor->eliminarBase($base);
        } catch (Throwable) {
            // La base temporal se recrea en la siguiente verificación.
        }

        if ($respaldo->exists) {
            $respaldo->update(['detalle' => 'Verificación fallida: '.$motivo]);
        }

        return self::FAILURE;
    }
}
