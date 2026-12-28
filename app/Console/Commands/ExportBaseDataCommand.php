<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Import\BaseDataExporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * El camino de vuelta de `import:base-data`: escribe la plantilla canónica con las existencias de hoy, para cargar otra
 * base vacía. Solo lee. El archivo lleva costos y proveedores reales: nunca va al repositorio.
 */
#[Signature('export:base-data
    {file : Ruta del .xlsx que se va a crear}')]
#[Description('Escribe la plantilla canónica de import:base-data con las materias primas y las existencias actuales')]
class ExportBaseDataCommand extends Command
{
    public function handle(BaseDataExporter $exporter): int
    {
        $path = (string) $this->argument('file');

        if (file_exists($path)) {
            $this->error("Ya existe {$path}: usa otro nombre para no perderlo.");

            return self::FAILURE;
        }

        $counts = $exporter->write($path);

        $this->table(['Hoja', 'Filas'], collect($counts)->map(fn (int $count, string $sheet): array => [$sheet, $count])->values()->all());
        $this->info("Plantilla lista en {$path}.");

        return self::SUCCESS;
    }
}
