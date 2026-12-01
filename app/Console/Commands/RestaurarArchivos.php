<?php

namespace App\Console\Commands;

use App\Models\Producto;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Restaura desde el espejo las imágenes del catálogo que faltan (prueba P04 del
 * plan) y comprueba que cada producto vuelva a tener su foto y su banner: la
 * base de datos guarda la ruta, pero el archivo vive en el disco.
 */
#[Signature('respaldo:restaurar-archivos {--sobrescribir : Reemplaza también los archivos que ya existen}')]
#[Description('Restaura desde el espejo las imágenes del catálogo que faltan.')]
class RestaurarArchivos extends Command
{
    public function handle(): int
    {
        $origen = Storage::disk('public');
        $espejo = Storage::disk('espejo');
        $restaurados = 0;

        foreach ($espejo->allFiles() as $archivo) {
            if (str_starts_with($archivo, SincronizarArchivos::CARPETA_VERSIONES.'/')) {
                continue;
            }

            if ($this->option('sobrescribir') || ! $origen->exists($archivo)) {
                $origen->put($archivo, $espejo->get($archivo));
                $this->line("Restaurado: {$archivo}");
                $restaurados++;
            }
        }

        $this->info($restaurados === 0 ? 'No faltaba ningún archivo.' : "{$restaurados} archivo(s) restaurado(s) desde el espejo.");

        $faltantes = $this->referenciasSinArchivo();

        if ($faltantes !== []) {
            $this->error('Productos cuya imagen sigue sin archivo: '.implode(', ', $faltantes));

            return self::FAILURE;
        }

        $this->info('Todas las imágenes y banners referenciados por los productos existen.');

        return self::SUCCESS;
    }

    /**
     * Rutas de imagen o banner guardadas en productos que no existen en el disco.
     *
     * @return list<string>
     */
    private function referenciasSinArchivo(): array
    {
        $disco = Storage::disk('public');

        return Producto::query()
            ->get(['imagen', 'promocion_banner'])
            ->flatMap(fn (Producto $producto) => [$producto->imagen, $producto->promocion_banner])
            ->filter(fn (?string $ruta) => $ruta !== null && ! $disco->exists($ruta))
            ->values()
            ->all();
    }
}
