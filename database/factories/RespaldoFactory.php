<?php

namespace Database\Factories;

use App\Enums\TipoRespaldo;
use App\Models\Respaldo;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Respaldo>
 */
class RespaldoFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tipo' => TipoRespaldo::Completo,
            'archivo' => 'respaldos/logicoffee-'.fake()->date('Y-m-d').'_110000.sql.gz',
            'bytes' => fake()->numberBetween(10_000, 5_000_000),
            'destino' => null,
            'exitoso' => true,
            'detalle' => null,
            'verificado_en' => null,
        ];
    }

    public function fallido(string $detalle = 'mysqldump terminó con error'): static
    {
        return $this->state(fn () => ['exitoso' => false, 'detalle' => $detalle]);
    }

    public function incremental(string $archivo): static
    {
        return $this->state(fn () => ['tipo' => TipoRespaldo::Incremental, 'archivo' => $archivo]);
    }
}
