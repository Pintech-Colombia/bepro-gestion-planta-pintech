<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Los valores de `alerts.type` y `alerts.severity` pasan al inglés, como los demás enums (auditoría de enums, PR 4), y
 * `alerts.type` recibe su CHECK. Las etiquetas en español no cambian: salen de `label()`.
 *
 * En PostgreSQL: quitar el CHECK de severidad, traducir las filas, cambiar el default y crear los dos CHECK
 * (`{tabla}_{columna}_check`). En SQLite el CHECK de severidad ya se había perdido al reconstruir la tabla; se traducen
 * las filas y se cambia el default.
 *
 * Excepción aceptada a «migraciones compatibles con la imagen anterior» (CLAUDE.md, CL-81): esa imagen no reconoce los
 * valores en inglés. Se aceptó porque solo existe staging (10 alertas al 2026-12-11) y producción arranca con todas las
 * migraciones. Efectos conocidos en el despliegue a staging:
 * - entre la migración y el cambio de contenedores (segundos), la imagen vieja da error al leer alertas, y una alerta
 *   que su worker cree en español la rechaza el CHECK (el recálculo falla y se reintenta con el worker nuevo);
 * - si el chequeo de salud falla, `pintech-deploy` vuelve solo a la imagen anterior sin correr `down()`: hay que correr
 *   `migrate:rollback --step=1` con la imagen nueva enseguida.
 */
return new class extends Migration
{
    /** @var array<string, string> español => inglés */
    private const TYPES = [
        'stock_bajo' => 'low_stock',
        'vencimiento_proximo' => 'upcoming_expiration',
        'variacion_precio' => 'price_variation',
        'sobreconsumo' => 'overconsumption',
        'fallo_recalculo' => 'recalculation_failure',
    ];

    /** @var array<string, string> español => inglés */
    private const SEVERITIES = [
        'baja' => 'low',
        'media' => 'medium',
        'alta' => 'high',
    ];

    /** Los que no cambian de nombre. */
    private const UNCHANGED_TYPES = ['paint_development_request', 'sicoq'];

    public function up(): void
    {
        $this->translate(self::TYPES, self::SEVERITIES, 'medium', withTypeCheck: true);
    }

    public function down(): void
    {
        // La primera versión de la tabla no tenía CHECK de tipo.
        $this->translate(array_flip(self::TYPES), array_flip(self::SEVERITIES), 'media', withTypeCheck: false);
    }

    /**
     * @param  array<string, string>  $types
     * @param  array<string, string>  $severities
     */
    private function translate(array $types, array $severities, string $defaultSeverity, bool $withTypeCheck): void
    {
        $isPostgres = DB::connection()->getDriverName() === 'pgsql';

        if ($isPostgres) {
            DB::statement('ALTER TABLE alerts DROP CONSTRAINT IF EXISTS alerts_severity_check');
            DB::statement('ALTER TABLE alerts DROP CONSTRAINT IF EXISTS alerts_type_check');
        }

        foreach ($types as $from => $to) {
            DB::table('alerts')->where('type', $from)->update(['type' => $to]);
        }

        foreach ($severities as $from => $to) {
            DB::table('alerts')->where('severity', $from)->update(['severity' => $to]);
        }

        if (! $isPostgres) {
            Schema::table('alerts', function (Blueprint $table) use ($defaultSeverity): void {
                $table->string('severity')->default($defaultSeverity)->change();
            });

            return;
        }

        DB::statement("ALTER TABLE alerts ALTER COLUMN severity SET DEFAULT '{$defaultSeverity}'");
        DB::statement('ALTER TABLE alerts ADD CONSTRAINT alerts_severity_check CHECK (severity IN ('.$this->quoted(array_values($severities)).'))');

        if ($withTypeCheck) {
            DB::statement('ALTER TABLE alerts ADD CONSTRAINT alerts_type_check CHECK (type IN ('.$this->quoted([...array_values($types), ...self::UNCHANGED_TYPES]).'))');
        }
    }

    /**
     * @param  list<string>  $values
     */
    private function quoted(array $values): string
    {
        return implode(', ', array_map(fn (string $value): string => "'{$value}'", $values));
    }
};
