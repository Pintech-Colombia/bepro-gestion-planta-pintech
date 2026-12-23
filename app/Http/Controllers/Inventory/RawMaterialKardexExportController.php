<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inventory;

use App\Enums\Permission;
use App\Exports\RawMaterialKardexExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\RawMaterials\ExportRawMaterialKardexRequest;
use App\Models\RawMaterial;
use App\Services\Inventory\RawMaterialKardexService;
use App\Services\TimezoneService;
use App\Support\DownloadFileName;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * El Kardex de una MP en Excel: las mismas fechas y los mismos números de la pestaña, con todas las filas del rango.
 */
class RawMaterialKardexExportController extends Controller
{
    public function __construct(
        private readonly RawMaterialKardexService $kardex,
        private readonly TimezoneService $timezone,
    ) {}

    public function __invoke(ExportRawMaterialKardexRequest $request, RawMaterial $rawMaterial): BinaryFileResponse
    {
        $withCosts = $request->user()?->can(Permission::CostsView->value) ?? false;
        [$from, $to] = $request->kardexRange();
        $rawMaterial->load(['category:id,name', 'unitOfMeasure:id,name,symbol']);

        return Excel::download(new RawMaterialKardexExport(
            kardex: $this->kardex->complete($rawMaterial, $from, $to, $withCosts),
            header: [
                'code' => $rawMaterial->code,
                'category' => $rawMaterial->category?->name,
                'unit_name' => $rawMaterial->unitOfMeasure?->name,
                'unit_symbol' => $rawMaterial->unitOfMeasure?->symbol,
                'period' => $this->timezone->formatPlantDate($from).' a '.$this->timezone->formatPlantDate($to),
                'generated' => $this->timezone->formatPlantDateTime(now()).' · '.$request->user()?->name,
            ],
            withCosts: $withCosts,
        ), DownloadFileName::safe("kardex-{$rawMaterial->code}-{$from}-a-{$to}.xlsx"));
    }
}
