<?php

namespace App\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Operaciones de administración sobre el primario MySQL que necesitan el
 * usuario técnico de respaldos (conexión "respaldos").
 */
class ServidorMysql
{
    public function __construct(private DatabaseManager $baseDeDatos) {}

    /** Identificador del servidor: separa los binlogs de cada primario tras un failover. */
    public function identificador(): string
    {
        return (string) $this->conexion()->scalar('SELECT @@server_uuid');
    }

    /** Cierra el binlog actual y abre uno nuevo, para que el cerrado pueda subirse. */
    public function rotarBinlog(): void
    {
        $this->conexion()->unprepared('FLUSH BINARY LOGS');
    }

    /**
     * Recrea la base indicada y le carga un volcado .sql.gz. El volcado se lee
     * descomprimiéndolo al vuelo, sin escribir el .sql en disco.
     *
     * @throws RuntimeException si mysql no puede cargar el volcado.
     */
    public function restaurarVolcado(string $rutaVolcado, string $base): void
    {
        $this->conexion()->unprepared("DROP DATABASE IF EXISTS `{$base}`; CREATE DATABASE `{$base}`");

        $volcado = fopen('compress.zlib://'.$rutaVolcado, 'rb');

        if ($volcado === false) {
            throw new RuntimeException("No se pudo abrir el volcado {$rutaVolcado}.");
        }

        $config = $this->conexion()->getConfig();

        try {
            $resultado = Process::env(['MYSQL_PWD' => (string) $config['password']])
                ->input($volcado)
                ->timeout(1800)
                ->run([
                    'mysql',
                    '--host='.$config['host'],
                    '--port='.$config['port'],
                    '--user='.$config['username'],
                    $base,
                ]);
        } finally {
            fclose($volcado);
        }

        if ($resultado->failed()) {
            throw new RuntimeException('mysql no pudo cargar el volcado: '.trim($resultado->errorOutput()));
        }
    }

    /**
     * Cantidad exacta de filas de cada tabla de la base.
     *
     * @return array<string, int>
     */
    public function filasPorTabla(string $base): array
    {
        $tablas = $this->conexion()->table('information_schema.tables')
            ->where('table_schema', $base)
            ->where('table_type', 'BASE TABLE')
            ->orderBy('table_name')
            ->pluck('table_name as tabla');

        return $tablas
            ->mapWithKeys(fn (string $tabla) => [$tabla => $this->conexion()->table("{$base}.{$tabla}")->count()])
            ->all();
    }

    public function eliminarBase(string $base): void
    {
        $this->conexion()->unprepared("DROP DATABASE IF EXISTS `{$base}`");
    }

    private function conexion(): ConnectionInterface
    {
        return $this->baseDeDatos->connection('respaldos');
    }
}
