<?php

namespace App\Console\Commands;

use App\Enums\TipoRespaldo;
use App\Models\Respaldo;
use App\Support\CopiaExterna;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Throwable;

/**
 * Respaldo diario de los archivos subidos por los usuarios (fotos y banners
 * del catálogo, en storage/app/public): no están en la base de datos, así que
 * sin esta copia un desastre los perdería aunque se restaure el volcado.
 */
#[Signature('respaldo:archivos {--sin-subir : Solo genera el comprimido local, sin enviarlo a SharePoint}')]
#[Description('Comprime las imágenes del catálogo y las sube a SharePoint.')]
class RespaldarArchivos extends Command
{
    private const CARPETA = 'respaldos';

    public function handle(CopiaExterna $copia): int
    {
        $disco = Storage::disk('local');
        $disco->makeDirectory(self::CARPETA);

        $nombre = 'archivos-'.now()->format('Y-m-d_His').'.tar.gz';
        $archivo = self::CARPETA.'/'.$nombre;
        $ruta = $disco->path($archivo);

        $compresion = Process::timeout(600)->run(['tar', '-czf', $ruta, '-C', storage_path('app'), 'public']);

        if ($compresion->failed() || ! is_file($ruta)) {
            Log::error('Falló el respaldo de archivos.', ['salida' => $compresion->errorOutput()]);
            $this->error('No se pudo comprimir storage/app/public: '.trim($compresion->errorOutput()));
            Respaldo::registrar(['tipo' => TipoRespaldo::Archivos, 'archivo' => $archivo, 'exitoso' => false, 'detalle' => 'Falló tar: '.trim($compresion->errorOutput())]);

            return self::FAILURE;
        }

        $bytes = (int) filesize($ruta);
        $sha256 = (string) hash_file('sha256', $ruta);
        file_put_contents($ruta.'.sha256', "{$sha256}  {$nombre}\n");
        $this->info("Archivos comprimidos: {$archivo} (".Number::fileSize($bytes).')');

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
                Log::error('No se pudo subir el respaldo de archivos a SharePoint.', ['archivo' => $nombre, 'error' => $e->getMessage()]);
                $this->error('No se pudo subir a SharePoint: '.$e->getMessage());
                Respaldo::registrar(['tipo' => TipoRespaldo::Archivos, 'archivo' => $archivo, 'bytes' => $bytes, 'sha256' => $sha256, 'exitoso' => false, 'detalle' => 'No se subió a SharePoint: '.$e->getMessage()]);

                return self::FAILURE;
            }

            $this->info("Subido a SharePoint: {$url}");
        }

        Respaldo::registrar([
            'tipo' => TipoRespaldo::Archivos,
            'archivo' => $archivo,
            'bytes' => $bytes,
            'sha256' => $sha256,
            'destino' => $url,
            'cifrado' => $url !== null && $copia->cifra(),
            'exitoso' => true,
            'detalle' => $url === null ? $soloLocal : null,
        ]);

        return self::SUCCESS;
    }
}
