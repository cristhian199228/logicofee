<?php

namespace App\Models;

use App\Enums\TipoRespaldo;
use Database\Factories\RespaldoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Bitácora de cada copia de seguridad (exitosa o fallida). Grafana la consulta
 * para alertar si el último respaldo completo tiene más de 26 horas (EV010) o
 * si un respaldo falló (EV022).
 */
#[Fillable(['tipo', 'archivo', 'bytes', 'sha256', 'destino', 'cifrado', 'exitoso', 'detalle', 'verificado_en'])]
class Respaldo extends Model
{
    /** @use HasFactory<RespaldoFactory> */
    use HasFactory;

    /**
     * Anota el resultado de un respaldo. Si la base de datos no está disponible
     * (justo el caso de un desastre) solo se deja en el log: la bitácora nunca
     * debe ocultar ni cambiar el resultado del respaldo.
     *
     * @param  array{tipo: TipoRespaldo, archivo: string, bytes?: int|null, sha256?: string|null, destino?: string|null, cifrado?: bool, exitoso: bool, detalle?: string|null}  $atributos
     */
    public static function registrar(array $atributos): void
    {
        try {
            static::create($atributos);
        } catch (Throwable $e) {
            Log::warning('No se pudo anotar el respaldo en la bitácora.', [
                'archivo' => $atributos['archivo'],
                'exitoso' => $atributos['exitoso'],
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Respaldos de un tipo que terminaron bien. */
    #[Scope]
    protected function exitosos(Builder $query, TipoRespaldo $tipo): Builder
    {
        return $query->where('tipo', $tipo)->where('exitoso', true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo' => TipoRespaldo::class,
            'bytes' => 'integer',
            'cifrado' => 'boolean',
            'exitoso' => 'boolean',
            'verificado_en' => 'datetime',
        ];
    }
}
