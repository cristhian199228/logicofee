<?php

namespace App\Console\Commands;

use App\Enums\TipoRespaldo;
use App\Models\Respaldo;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Espejo de las imágenes del catálogo cada 5 minutos (RPO de 5 minutos para
 * archivos). Copia los archivos nuevos o modificados de storage/app/public al
 * disco "espejo"; antes de reemplazar uno, guarda la versión anterior en
 * .versiones/. Nunca borra del espejo lo que se borró del original: así un
 * borrado accidental se puede deshacer con respaldo:restaurar-archivos.
 */
#[Signature('respaldo:sincronizar-archivos')]
#[Description('Copia al espejo las imágenes nuevas o modificadas del catálogo.')]
class SincronizarArchivos extends Command
{
    public const CARPETA_VERSIONES = '.versiones';

    public function handle(): int
    {
        $origen = Storage::disk('public');
        $espejo = Storage::disk('espejo');
        $nuevos = 0;
        $actualizados = 0;

        try {
            foreach ($origen->allFiles() as $archivo) {
                if (str_starts_with(basename($archivo), '.')) {
                    continue;
                }

                if (! $espejo->exists($archivo)) {
                    $this->copiar($origen, $espejo, $archivo);
                    $nuevos++;

                    continue;
                }

                if ($origen->size($archivo) !== $espejo->size($archivo) || $origen->lastModified($archivo) > $espejo->lastModified($archivo)) {
                    $espejo->move($archivo, self::CARPETA_VERSIONES.'/'.$archivo.'.'.now()->format('YmdHis'));
                    $this->copiar($origen, $espejo, $archivo);
                    $actualizados++;
                }
            }
        } catch (Throwable $e) {
            Log::error('Falló la sincronización de archivos.', ['error' => $e->getMessage()]);
            $this->error('No se pudo sincronizar el espejo: '.$e->getMessage());
            Respaldo::registrar([
                'tipo' => TipoRespaldo::Sincronizacion,
                'archivo' => 'espejo',
                'exitoso' => false,
                'detalle' => 'Falló la sincronización: '.$e->getMessage(),
            ]);

            return self::FAILURE;
        }

        if ($nuevos + $actualizados === 0) {
            $this->info('El espejo ya está al día.');

            return self::SUCCESS;
        }

        $detalle = "{$nuevos} archivo(s) nuevo(s) y {$actualizados} actualizado(s) copiados al espejo.";
        Respaldo::registrar(['tipo' => TipoRespaldo::Sincronizacion, 'archivo' => 'espejo', 'exitoso' => true, 'detalle' => $detalle]);
        $this->info($detalle);

        return self::SUCCESS;
    }

    private function copiar(Filesystem $origen, Filesystem $destino, string $archivo): void
    {
        $flujo = $origen->readStream($archivo);

        try {
            $destino->writeStream($archivo, $flujo);
        } finally {
            if (is_resource($flujo)) {
                fclose($flujo);
            }
        }
    }
}
