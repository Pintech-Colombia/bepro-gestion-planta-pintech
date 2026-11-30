<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\DecimalCalculator;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Series por periodo para los gráficos: suma valores por día, semana (de lunes a domingo) o mes, con bcmath, y deja
 * en 0 los periodos sin datos. Lo usan el dashboard (kilos producidos) y la ficha de MP (consumo y entradas).
 *
 * Suma con 4 decimales y redondea solo el total de cada periodo, como las cifras de las tarjetas: así una barra y la
 * cifra del mes no difieren por redondeos intermedios.
 */
final class PeriodSeries
{
    public const DAY = 'day';

    public const WEEK = 'week';

    public const MONTH = 'month';

    public function __construct(private readonly DecimalCalculator $calculator) {}

    /**
     * El primer día del periodo más viejo de una serie que termina en `$today`. Los meses se cuentan desde el día 1:
     * restar meses a un 31 desborda al mes siguiente (31 de enero − 11 meses = 3 de marzo).
     */
    public static function start(CarbonImmutable $today, string $unit, int $count): CarbonImmutable
    {
        return match ($unit) {
            self::DAY => $today->subDays($count - 1),
            self::WEEK => $today->startOfWeek(CarbonInterface::MONDAY)->subWeeks($count - 1),
            self::MONTH => $today->startOfMonth()->subMonths($count - 1),
            default => throw new \InvalidArgumentException("Periodo desconocido: {$unit}"),
        };
    }

    /**
     * @param  iterable<array{date: string, key: string, value: string}>  $rows  Cada fila suma `value` a la serie `key`
     *                                                                           del periodo de `date` (Y-m-d).
     * @param  list<string>  $keys  Las series: cada periodo las trae todas, en 0 si no hubo datos.
     * @return list<array<string, string>> `period` (Y-m-d, o Y-m en meses) más una entrada por serie
     */
    public function build(CarbonImmutable $today, string $unit, int $count, array $keys, iterable $rows, int $scale): array
    {
        $format = $unit === self::MONTH ? 'Y-m' : 'Y-m-d';
        $start = self::start($today, $unit, $count);
        $buckets = [];

        for ($i = 0; $i < $count; $i++) {
            $buckets[$start->add($unit, $i)->format($format)] = array_fill_keys($keys, '0');
        }

        foreach ($rows as $row) {
            $date = CarbonImmutable::parse($row['date']);
            $period = ($unit === self::WEEK ? $date->startOfWeek(CarbonInterface::MONDAY) : $date)->format($format);

            if (isset($buckets[$period][$row['key']])) {
                $buckets[$period][$row['key']] = $this->calculator->add($buckets[$period][$row['key']], $row['value']);
            }
        }

        $series = [];

        foreach ($buckets as $period => $values) {
            $series[] = [
                'period' => (string) $period,
                ...array_map(fn (string $value): string => $this->calculator->round($value, $scale), $values),
            ];
        }

        return $series;
    }
}
