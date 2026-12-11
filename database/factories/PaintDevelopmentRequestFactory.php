<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PaintDevelopmentRequestStatus;
use App\Models\PaintDevelopmentRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaintDevelopmentRequest>
 */
class PaintDevelopmentRequestFactory extends Factory
{
    protected $model = PaintDevelopmentRequest::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'request_number' => fake()->unique()->randomNumber(5),
            'status' => PaintDevelopmentRequestStatus::Draft,
            'client_name' => fake()->company(),
            'project_name' => fake()->words(3, true),
            'responsible' => fake()->name(),
            'city' => fake()->city(),
            // Futura: una fecha de muestra pasada no deja enviar el borrador a revisión (D-PDR2).
            'sample_due_date' => now()->addDays(fake()->numberBetween(7, 60))->toDateString(),
            'current_product' => fake()->optional()->word(),
            'context_payload' => [
                // Códigos de `PaintDevelopmentOptions`, no etiquetas.
                'sustrato' => fake()->randomElement(['carbon_steel', 'galvanized_steel', 'aluminum', 'concrete']),
                'estado_superficie' => fake()->randomElement(['new_unpainted', 'painted_good']),
                'pintura_existente' => 'no',
                'preparacion' => ['cleaning_degreasing'],
                'exposicion' => ['interior'],
                'agua_humedad' => 'ambient_humidity',
                'ciclos_termicos' => 'no',
            ],
            'performance_payload' => [
                'funcion' => ['anticorrosive'],
                'vida_util' => '5_to_10_years',
                'prioridad' => 'max_protection',
                'color' => 'RAL 7040',
                'brillo' => 'semi_matte',
                'textura' => 'smooth',
                'cubricion' => 'two_coats',
                'retencion' => 'high',
                'indispensable' => 'Buena adherencia',
            ],
            'application_payload' => [
                'metodo' => ['airless'],
                'geometria' => 'large_structures',
                'manos' => 2,
                'repinte' => '24 horas',
                'servicio' => '72 horas',
                'antidescuelgue' => 'normal',
                'vehiculo' => 'waterborne',
                'tecnologia' => 'epoxy',
                'componentes' => '2k',
                'ajustador' => 'no',
                'sistema_capas' => 'Imprimante epóxico + acabado poliuretano',
            ],
            'specifications_payload' => [
                'secados' => 'Tacto 2h, repinte 24h, servicio 7 días',
                'estabilidad' => '12 meses a 10–30 °C',
                'presentacion' => ['gallon', 'five_gallons'],
                'consumo' => '300 galones/mes',
                'frecuencia' => 'monthly',
                'meta_competidor' => 'match_performance',
                'costo_objetivo' => '$28.000 COP/kg',
                'cantidad_prueba' => '5 galones',
                'aprobador' => fake()->name(),
                'forma_aprobacion' => 'field_trial',
                'criterios_aprobacion' => 'Aprobación por el cliente final',
            ],
            'schema_version' => 1,
            'created_by' => User::factory(),
        ];
    }

    public function submitted(): static
    {
        return $this->state(fn () => [
            'status' => PaintDevelopmentRequestStatus::Submitted,
        ]);
    }

    public function inReview(): static
    {
        return $this->state(fn () => [
            'status' => PaintDevelopmentRequestStatus::InReview,
        ]);
    }

    public function approved(): static
    {
        return $this->state(fn () => [
            'status' => PaintDevelopmentRequestStatus::Approved,
        ]);
    }
}
