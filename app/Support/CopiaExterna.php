<?php

namespace App\Support;

use Illuminate\Contracts\Config\Repository as Configuracion;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Copia de los respaldos fuera del sitio (SharePoint). Si hay clave de
 * cifrado configurada, se sube una copia cifrada con GPG (AES-256) y nunca
 * el archivo en claro. Para descifrar:
 * gpg --batch --pinentry-mode loopback --passphrase-fd 0 -d archivo.gpg > archivo
 */
class CopiaExterna
{
    public function __construct(
        private RepositorioSharePoint $sharepoint,
        private Configuracion $configuracion,
    ) {}

    public function estaConfigurada(): bool
    {
        return $this->sharepoint->estaConfigurado();
    }

    public function cifra(): bool
    {
        return (string) $this->configuracion->get('services.sharepoint.clave_cifrado') !== '';
    }

    /**
     * Envía el archivo y devuelve su URL en SharePoint.
     *
     * @throws RuntimeException si no se puede cifrar o SharePoint rechaza la subida.
     */
    public function enviar(string $ruta, string $nombre): string
    {
        if (! $this->cifra()) {
            return $this->sharepoint->subir($ruta, $nombre);
        }

        $cifrado = $ruta.'.gpg';
        $resultado = Process::input((string) $this->configuracion->get('services.sharepoint.clave_cifrado'))
            ->timeout(600)
            ->run([
                'gpg', '--batch', '--yes', '--pinentry-mode', 'loopback', '--passphrase-fd', '0',
                '--symmetric', '--cipher-algo', 'AES256', '--output', $cifrado, $ruta,
            ]);

        if ($resultado->failed() || ! is_file($cifrado)) {
            @unlink($cifrado);

            throw new RuntimeException('No se pudo cifrar el respaldo: '.trim($resultado->errorOutput()));
        }

        try {
            return $this->sharepoint->subir($cifrado, $nombre.'.gpg');
        } finally {
            @unlink($cifrado);
        }
    }
}
