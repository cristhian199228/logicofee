<?php

namespace App\Enums;

enum TipoRespaldo: string
{
    case Completo = 'completo';
    case Incremental = 'incremental';
    case Archivos = 'archivos';
    case Sincronizacion = 'sincronizacion';

    public function descripcion(): string
    {
        return match ($this) {
            self::Completo => 'Volcado completo de la base de datos',
            self::Incremental => 'Binlog con los cambios desde el último volcado',
            self::Archivos => 'Imágenes y banners del catálogo',
            self::Sincronizacion => 'Espejo de las imágenes cada 5 minutos',
        };
    }
}
