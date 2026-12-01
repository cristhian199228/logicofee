<?php

namespace App\Console\Commands;

use App\Enums\TipoRespaldo;
use App\Models\Respaldo;
use App\Support\CopiaExterna;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Throwable;

/**
 * Respaldo diario de la base de datos: genera un volcado comprimido con
 * mysqldump desde el primario y lo sube a la carpeta de respaldos en
 * SharePoint. Se programa en routes/console.php todos los días a las 11:00.
 *
 * El volcado anota (comentado) el conjunto GTID del momento del respaldo: con
 * él, docker/continuidad/restaurar-pitr.sh aplica después solo los binlogs
 * posteriores para recuperar hasta un punto en el tiempo. Cada ejecución,
 * exitosa o no, queda en la tabla respaldos.
 */
#[Signature('respaldo:base-de-datos {--sin-subir : Solo genera el volcado local, sin enviarlo a SharePoint}')]
#[Description('Genera un volcado comprimido de la base de datos y lo sube a SharePoint.')]
class RespaldarBaseDeDatos extends Command
{
    private const CARPETA = 'respaldos';

    public function handle(CopiaExterna $copia): int
    {
        $disco = Storage::disk('local');
        $disco->makeDirectory(self::CARPETA);

        $nombre = 'logicoffee-'.now()->format('Y-m-d_His').'.sql.gz';
        $ruta = $disco->path(self::CARPETA.'/'.$nombre);

        $archivo = self::CARPETA.'/'.$nombre;

        if (! $this->generarVolcado($ruta)) {
            $this->registrar($archivo, null, null, false, 'Falló la generación del volcado.');

            return self::FAILURE;
        }

        $bytes = (int) filesize($ruta);
        $sha256 = $this->sumaDeComprobacion($ruta, $nombre);
        $this->info("Volcado generado: {$archivo} (".Number::fileSize($bytes).')');
        $this->line("SHA-256: {$sha256}");

        $subir = ! $this->option('sin-subir');

        if ($subir && ! $copia->estaConfigurada()) {
            $this->warn('SharePoint no está configurado (variables SHAREPOINT_*): se guarda solo la copia local.');
            $subir = false;
        }

        $soloLocal = $this->option('sin-subir') ? 'Solo copia local (--sin-subir).' : 'Solo copia local: SharePoint sin configurar.';

        $url = null;

        if ($subir) {
            try {
                $url = $copia->enviar($ruta, $nombre);
            } catch (Throwable $e) {
                Log::error('No se pudo subir el respaldo a SharePoint.', ['archivo' => $nombre, 'error' => $e->getMessage()]);
                $this->error('No se pudo subir a SharePoint: '.$e->getMessage());
                $this->registrar($archivo, $bytes, null, false, 'Volcado local generado, pero no se subió a SharePoint: '.$e->getMessage(), $sha256);

                return self::FAILURE;
            }

            $this->info("Subido a SharePoint: {$url}");
        }

        $this->registrar($archivo, $bytes, $url, true, $url === null ? $soloLocal : null, $sha256, $url !== null && $copia->cifra());
        $this->depurarRespaldosLocales($disco);

        return self::SUCCESS;
    }

    /** Escribe <volcado>.sha256 (formato de sha256sum) para comprobar la integridad antes de restaurar. */
    private function sumaDeComprobacion(string $ruta, string $nombre): string
    {
        $sha256 = (string) hash_file('sha256', $ruta);
        file_put_contents($ruta.'.sha256', "{$sha256}  {$nombre}\n");

        return $sha256;
    }

    private function registrar(string $archivo, ?int $bytes, ?string $destino, bool $exitoso, ?string $detalle, ?string $sha256 = null, bool $cifrado = false): void
    {
        Respaldo::registrar([
            'tipo' => TipoRespaldo::Completo,
            'archivo' => $archivo,
            'bytes' => $bytes,
            'sha256' => $sha256,
            'destino' => $destino,
            'cifrado' => $cifrado,
            'exitoso' => $exitoso,
            'detalle' => $detalle,
        ]);
    }

    /**
     * Ejecuta mysqldump contra el primario con el usuario técnico de respaldos
     * y comprime el resultado. Se ejecutan como dos procesos separados, sin
     * tubería, para que un fallo de mysqldump no quede oculto por el código de
     * salida de gzip.
     */
    private function generarVolcado(string $ruta): bool
    {
        $conexion = config('database.connections.respaldos');
        $rutaSql = substr($ruta, 0, -strlen('.gz'));

        $volcado = Process::env(['MYSQL_PWD' => (string) $conexion['password']])
            ->timeout(600)
            ->run([
                'mysqldump',
                '--host='.$conexion['host'],
                '--port='.$conexion['port'],
                '--user='.$conexion['username'],
                '--single-transaction',
                '--set-gtid-purged=COMMENTED',
                '--no-tablespaces',
                '--routines',
                '--triggers',
                '--events',
                '--result-file='.$rutaSql,
                $conexion['database'],
            ]);

        if ($volcado->failed()) {
            @unlink($rutaSql);
            Log::error('Falló la generación del volcado de la base de datos.', ['salida' => $volcado->errorOutput()]);
            $this->error('No se pudo generar el volcado: '.trim($volcado->errorOutput()));

            return false;
        }

        $compresion = Process::timeout(300)->run(['gzip', '-f', $rutaSql]);

        if ($compresion->failed() || ! is_file($ruta) || filesize($ruta) === 0) {
            Log::error('Falló la compresión del volcado de la base de datos.', ['salida' => $compresion->errorOutput()]);
            $this->error('No se pudo comprimir el volcado: '.trim($compresion->errorOutput()));

            return false;
        }

        return true;
    }

    /** Conserva localmente solo los respaldos de los últimos días configurados. */
    private function depurarRespaldosLocales(Filesystem $disco): void
    {
        $limite = now()->subDays((int) config('services.sharepoint.dias_locales', 7))->getTimestamp();

        foreach ($disco->files(self::CARPETA) as $archivo) {
            if ($disco->lastModified($archivo) < $limite) {
                $disco->delete($archivo);
                $this->line("Respaldo local antiguo eliminado: {$archivo}");
            }
        }
    }
}
