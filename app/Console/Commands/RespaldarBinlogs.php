<?php

namespace App\Console\Commands;

use App\Enums\TipoRespaldo;
use App\Models\Respaldo;
use App\Support\CopiaExterna;
use App\Support\ServidorMysql;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use RuntimeException;
use Throwable;

/**
 * Respaldo incremental cada 5 minutos (RPO de 5 minutos incluso si se pierde el sitio). El servicio respaldo-binlogs ya copia en
 * tiempo real el binlog del primario a storage/app/private/respaldos/binlogs;
 * este comando cierra el binlog en curso (FLUSH BINARY LOGS) y sube a
 * SharePoint los binlogs cerrados que todavía no tienen copia fuera del sitio.
 * Así el RPO ante la pérdida total del sitio es de 5 minutos como máximo.
 */
#[Signature('respaldo:binlogs {--sin-subir : Solo rota el binlog y anota los cerrados, sin enviarlos a SharePoint}')]
#[Description('Rota el binlog del primario y sube a SharePoint los binlogs cerrados pendientes.')]
class RespaldarBinlogs extends Command
{
    private const CARPETA = 'respaldos/binlogs';

    public function handle(ServidorMysql $servidor, CopiaExterna $copia): int
    {
        $disco = Storage::disk('local');

        try {
            $servidor->rotarBinlog();
            $primarioActual = $servidor->identificador();
        } catch (Throwable $e) {
            Log::error('No se pudo rotar el binlog del primario.', ['error' => $e->getMessage()]);
            $this->error('No se pudo rotar el binlog del primario: '.$e->getMessage());
            Respaldo::registrar([
                'tipo' => TipoRespaldo::Incremental,
                'archivo' => self::CARPETA,
                'exitoso' => false,
                'detalle' => 'No se pudo rotar el binlog: '.$e->getMessage(),
            ]);

            return self::FAILURE;
        }

        $subir = ! $this->option('sin-subir');

        if ($subir && ! $copia->estaConfigurada()) {
            $this->warn('SharePoint no está configurado (variables SHAREPOINT_*): se guarda solo la copia local.');
            $subir = false;
        }

        $soloLocal = $this->option('sin-subir') ? 'Solo copia local (--sin-subir).' : 'Solo copia local: SharePoint sin configurar.';
        $pendientes = $this->binlogsPendientes($disco, $primarioActual, $subir);

        if ($pendientes->isEmpty()) {
            $this->info('No hay binlogs cerrados pendientes de respaldo.');
        }

        $huboFallos = false;

        foreach ($pendientes as $archivo) {
            $huboFallos = ! $this->respaldar($disco, $archivo, $subir ? $copia : null, $soloLocal) || $huboFallos;
        }

        $this->depurarBinlogsLocales($disco);

        return $huboFallos ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Binlogs cerrados sin respaldo registrado. En la carpeta del primario
     * actual el binlog más reciente sigue abierto (lo está escribiendo
     * respaldo-binlogs), así que se deja para la siguiente ejecución.
     *
     * @return Collection<int, string>
     */
    private function binlogsPendientes(Filesystem $disco, string $primarioActual, bool $subir): Collection
    {
        $respaldados = Respaldo::query()
            ->exitosos(TipoRespaldo::Incremental)
            ->when($subir, fn ($consulta) => $consulta->whereNotNull('destino'))
            ->pluck('archivo')
            ->flip();

        return collect($disco->directories(self::CARPETA))
            ->flatMap(function (string $carpeta) use ($disco, $primarioActual) {
                $binlogs = collect($disco->files($carpeta))
                    ->filter(fn (string $archivo) => preg_match('/\/mysql-bin\.\d+$/', $archivo) === 1)
                    ->sort()
                    ->values();

                return basename($carpeta) === $primarioActual ? $binlogs->slice(0, -1) : $binlogs;
            })
            ->reject(fn (string $archivo) => $respaldados->has($archivo))
            ->values();
    }

    private function respaldar(Filesystem $disco, string $archivo, ?CopiaExterna $copia, string $soloLocal): bool
    {
        $ruta = $disco->path($archivo);
        $bytes = (int) $disco->size($archivo);
        $sha256 = (string) hash_file('sha256', $ruta);
        $destino = null;

        if ($copia !== null) {
            $nombre = 'binlog-'.basename(dirname($archivo)).'-'.basename($archivo).'.gz';

            try {
                $destino = $this->comprimirYSubir($copia, $ruta, $nombre);
            } catch (Throwable $e) {
                Log::error('No se pudo subir el binlog a SharePoint.', ['archivo' => $archivo, 'error' => $e->getMessage()]);
                $this->error("No se pudo subir {$archivo}: ".$e->getMessage());
                Respaldo::registrar([
                    'tipo' => TipoRespaldo::Incremental,
                    'archivo' => $archivo,
                    'bytes' => $bytes,
                    'sha256' => $sha256,
                    'exitoso' => false,
                    'detalle' => 'No se subió a SharePoint: '.$e->getMessage(),
                ]);

                return false;
            }
        }

        Respaldo::registrar([
            'tipo' => TipoRespaldo::Incremental,
            'archivo' => $archivo,
            'bytes' => $bytes,
            'sha256' => $sha256,
            'destino' => $destino,
            'cifrado' => $destino !== null && $copia?->cifra() === true,
            'exitoso' => true,
            'detalle' => $destino === null ? $soloLocal : null,
        ]);

        $this->info("Binlog respaldado: {$archivo} (".Number::fileSize($bytes).')'.($destino !== null ? " → {$destino}" : ''));

        return true;
    }

    /** Comprime una copia del binlog (el original se conserva para restaurar) y la sube. */
    private function comprimirYSubir(CopiaExterna $copia, string $ruta, string $nombre): string
    {
        $comprimido = $ruta.'.gz';
        $compresion = Process::timeout(300)->run(['gzip', '-k', '-f', $ruta]);

        if ($compresion->failed() || ! is_file($comprimido)) {
            throw new RuntimeException('No se pudo comprimir el binlog: '.trim($compresion->errorOutput()));
        }

        try {
            return $copia->enviar($comprimido, $nombre);
        } finally {
            @unlink($comprimido);
        }
    }

    /** Elimina las copias locales ya respaldadas con más días de los configurados. */
    private function depurarBinlogsLocales(Filesystem $disco): void
    {
        $limite = now()->subDays((int) config('services.sharepoint.dias_locales', 7))->getTimestamp();

        $respaldados = Respaldo::query()->exitosos(TipoRespaldo::Incremental)->pluck('archivo')->flip();

        foreach ($disco->allFiles(self::CARPETA) as $archivo) {
            if ($respaldados->has($archivo) && $disco->lastModified($archivo) < $limite) {
                $disco->delete($archivo);
                $this->line("Binlog local antiguo eliminado: {$archivo}");
            }
        }
    }
}
