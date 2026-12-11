<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * Las opciones cerradas del cuestionario de la solicitud de desarrollo (auditoría de enums, PR 5). Es la única fuente:
 * la validación acepta solo estos códigos, el JSON guarda el código y el formulario, el detalle y el PDF muestran la
 * etiqueta. Un código no se renombra (ya puede estar guardado); la etiqueta sí se puede corregir.
 *
 * Los campos de texto libre que acompañan a «Otro» u «Otra» (`otro_sustrato`, `otra_tecnologia`) y los demás campos
 * abiertos del cuestionario no están aquí.
 */
final class PaintDevelopmentOptions
{
    /**
     * Bloque del JSON => campo => código => etiqueta, en el orden en que se muestran.
     *
     * @var array<string, array<string, array<string, string>>>
     */
    public const LISTS = [
        'context_payload' => [
            'sustrato' => [
                'carbon_steel' => 'Acero al carbono',
                'galvanized_steel' => 'Acero galvanizado',
                'aluminum' => 'Aluminio',
                'concrete' => 'Concreto o mortero',
                'wood' => 'Madera',
                'plastic' => 'Plástico',
                'masonry' => 'Mampostería',
                'other' => 'Otro',
            ],
            'estado_superficie' => [
                'new_unpainted' => 'Nueva / sin pintar',
                'painted_good' => 'Pintada en buen estado',
                'painted_deteriorated' => 'Pintada deteriorada',
                'rusted_contaminated' => 'Oxidada o contaminada',
                'unknown' => 'No se conoce',
            ],
            'pintura_existente' => [
                'yes' => 'Sí',
                'no' => 'No',
                'unknown' => 'No se sabe',
            ],
            'preparacion' => [
                'cleaning_degreasing' => 'Limpieza / desengrase',
                'hand_sanding' => 'Lijado manual',
                'power_tool' => 'Herramienta mecánica',
                'abrasive_blasting' => 'Chorro abrasivo',
                'chemical_treatment' => 'Tratamiento químico',
                'none' => 'Ninguna / no definida',
            ],
            'exposicion' => [
                'interior' => 'Interior',
                'exterior' => 'Exterior',
                'immersion' => 'Inmersión',
                'buried' => 'Enterrado',
                'tank_interior' => 'Interior de tanque',
                'under_insulation' => 'Bajo aislamiento / CUI',
            ],
            'agua_humedad' => [
                'dry' => 'Ninguno o ambiente seco',
                'ambient_humidity' => 'Humedad ambiental',
                'frequent_condensation' => 'Condensación frecuente',
                'splash_washdown' => 'Salpicadura o lavado',
                'continuous_immersion' => 'Inmersión continua',
            ],
            'corrosividad' => [
                'undefined' => 'No definida',
                'c1' => 'C1 — Muy baja',
                'c2' => 'C2 — Baja',
                'c3' => 'C3 — Media',
                'c4' => 'C4 — Alta',
                'c5' => 'C5 — Muy alta',
                'cx' => 'CX — Extrema',
            ],
            'ciclos_termicos' => [
                'frequent' => 'Sí, frecuentes',
                'occasional' => 'Sí, ocasionales',
                'no' => 'No',
                'unknown' => 'No se sabe',
            ],
        ],
        'performance_payload' => [
            'funcion' => [
                'decorative' => 'Decorativa',
                'anticorrosive' => 'Anticorrosiva',
                'waterproofing' => 'Impermeabilizante',
                'chemical_resistance' => 'Resistencia química',
                'wear_resistance' => 'Resistencia al desgaste',
                'sanitary' => 'Sanitaria / fácil limpieza',
                'high_temperature' => 'Alta temperatura',
                'uv_resistance' => 'Resistencia UV',
                'adhesion_promotion' => 'Promoción de adherencia',
            ],
            'vida_util' => [
                'under_2_years' => 'Menos de 2 años',
                '2_to_5_years' => '2–5 años',
                '5_to_10_years' => '5–10 años',
                '10_to_15_years' => '10–15 años',
                'over_15_years' => 'Más de 15 años',
                'by_testing' => 'Por definir mediante ensayo',
            ],
            'prioridad' => [
                'max_protection' => 'Máxima protección',
                'ease_of_application' => 'Facilidad de aplicación',
                'fast_drying' => 'Secado rápido',
                'aesthetic_finish' => 'Acabado estético',
                'low_cost' => 'Bajo costo',
                'low_odor_voc' => 'Bajo olor / bajo VOC',
                'balanced' => 'Equilibrio general',
            ],
            'pruebas' => [
                'pull_off' => 'Adherencia / pull-off',
                'salt_spray' => 'Cámara salina',
                'abrasion' => 'Abrasión',
                'immersion' => 'Inmersión',
                'uv_weathering' => 'UV / intemperismo',
                'thermal_cycling' => 'Ciclos térmicos',
            ],
            'brillo' => [
                'matte' => 'Mate',
                'semi_matte' => 'Semimate',
                'satin' => 'Satinado',
                'semi_gloss' => 'Semibrillante',
                'gloss' => 'Brillante',
                'not_critical' => 'No es crítico',
            ],
            'textura' => [
                'smooth' => 'Lisa',
                'rough' => 'Rugosa',
                'anti_slip' => 'Antideslizante',
                'hammered' => 'Martillada',
                'metallic' => 'Metalizada',
                'other' => 'Otra',
                'not_critical' => 'No es crítica',
            ],
            'cubricion' => [
                'one_coat' => 'Una mano',
                'two_coats' => 'Dos manos',
                'per_system_thickness' => 'Según espesor del sistema',
                'not_critical' => 'No es crítica',
            ],
            'retencion' => [
                'critical' => 'Crítica',
                'high' => 'Alta',
                'medium' => 'Media',
                'low' => 'Baja',
                'not_applicable' => 'No aplica',
            ],
        ],
        'application_payload' => [
            'metodo' => [
                'airless' => 'Airless',
                'conventional_spray' => 'Pistola convencional',
                'roller' => 'Rodillo',
                'brush' => 'Brocha',
                'dipping' => 'Inmersión',
                'other' => 'Otro',
            ],
            'geometria' => [
                'large_structures' => 'Estructuras grandes',
                'small_parts' => 'Piezas pequeñas',
                'pipes' => 'Tuberías',
                'tanks' => 'Tanques',
                'floors' => 'Pisos',
                'walls_ceilings' => 'Muros o techos',
                'complex_mixed' => 'Geometría compleja / mixta',
            ],
            'antidescuelgue' => [
                'critical' => 'Crítica — altos espesores verticales',
                'high' => 'Alta',
                'normal' => 'Normal',
                'not_applicable' => 'No aplica',
            ],
            'vehiculo' => [
                'waterborne' => 'Base agua',
                'solventborne' => 'Base solvente',
                'solids_100' => '100% sólidos',
                'no_preference' => 'Sin preferencia',
            ],
            'tecnologia' => [
                'epoxy' => 'Epóxica',
                'epoxy_novolac' => 'Epoxi-novolac',
                'polyurethane' => 'Poliuretano',
                'acrylic' => 'Acrílica',
                'alkyd' => 'Alquídica',
                'vinyl' => 'Vinílica',
                'silicone_high_temp' => 'Silicona / alta temperatura',
                'hybrid' => 'Híbrida',
                'no_preference' => 'Sin preferencia',
                'other' => 'Otra',
            ],
            'componentes' => [
                '1k' => '1K — Monocomponente',
                '2k' => '2K — Dos componentes',
                '3k' => '3K — Tres componentes',
                'no_preference' => 'Sin preferencia',
            ],
            'relacion_mezcla' => [
                'undefined' => 'No definida',
                '1_1' => '1:1 v/v',
                '2_1' => '2:1 v/v',
                '3_1' => '3:1 v/v',
                '4_1' => '4:1 v/v',
                '5_1' => '5:1 v/v',
                'other' => 'Otra',
            ],
            'ajustador' => [
                'no' => 'No',
                'max_5' => 'Sí, máximo 5%',
                'max_10' => 'Sí, máximo 10%',
                'per_application' => 'Sí, según aplicación',
            ],
            'restricciones' => [
                'low_odor' => 'Bajo olor',
                'low_voc' => 'Bajo VOC',
                'non_flammable' => 'No inflamable',
                'hap_free' => 'Sin HAP',
                'food_contact' => 'Contacto con alimentos',
                'other' => 'Otra restricción',
            ],
        ],
        'specifications_payload' => [
            'presentacion' => [
                'quart' => 'Cuarto de galón',
                'gallon' => 'Galón',
                'five_gallons' => '5 galones',
                'kit_per_kg' => 'Kit por kg',
                'drum' => 'Tambor',
                'other' => 'Otra',
            ],
            'frecuencia' => [
                'one_time' => 'Compra única',
                'weekly' => 'Semanal',
                'monthly' => 'Mensual',
                'quarterly' => 'Trimestral',
                'per_project' => 'Según proyecto',
                'to_be_defined' => 'Por definir',
            ],
            'meta_competidor' => [
                'match_performance' => 'Igualar desempeño',
                'exceed_performance' => 'Superar desempeño',
                'reduce_cost' => 'Reducir costo',
                'improve_application' => 'Mejorar aplicación',
                'no_reference' => 'Desarrollo sin referencia',
            ],
            'forma_aprobacion' => [
                'lab_application' => 'Aplicación en laboratorio',
                'field_trial' => 'Prueba industrial en campo',
                'lab_testing' => 'Ensayos de laboratorio',
                'competitor_comparison' => 'Comparación con competidor',
                'combined' => 'Combinación de criterios',
            ],
        ],
    ];

    /** La regla de un campo con opciones: solo sus códigos. */
    public static function rule(string $payload, string $field): In
    {
        return Rule::in(array_map('strval', array_keys(self::LISTS[$payload][$field])));
    }

    /**
     * Lo que se muestra de una respuesta: la etiqueta de cada código en los campos con opciones; el resto, igual.
     */
    public static function display(string $payload, string $field, mixed $value): mixed
    {
        $options = self::LISTS[$payload][$field] ?? null;

        if ($options === null) {
            return $value;
        }

        if (is_array($value)) {
            return array_map(fn (mixed $code): mixed => is_string($code) ? ($options[$code] ?? $code) : $code, $value);
        }

        return is_string($value) ? ($options[$value] ?? $value) : $value;
    }

    /**
     * Las listas para el formulario y el detalle: bloque => campo => opciones `{value, label}` en su orden.
     *
     * @return array<string, array<string, list<array{value: string, label: string}>>>
     */
    public static function forFrontend(): array
    {
        return array_map(
            fn (array $fields): array => array_map(
                fn (array $options): array => array_map(
                    fn (string|int $code, string $label): array => ['value' => (string) $code, 'label' => $label],
                    array_keys($options),
                    $options,
                ),
                $fields,
            ),
            self::LISTS,
        );
    }
}
