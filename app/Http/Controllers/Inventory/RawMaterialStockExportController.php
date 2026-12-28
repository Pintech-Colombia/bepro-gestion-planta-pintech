<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inventory;

use App\Exports\RawMaterialStockExport;
use App\Filters\RawMaterialFilter;
use App\Http\Controllers\Controller;
use App\Http\Requests\RawMaterials\IndexRawMaterialRequest;
use App\Models\RawMaterial;
use App\Services\Inventory\RawMaterialStockService;
use App\Services\TimezoneService;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Las existencias de MP por lote en Excel, para contar la bodega: con los filtros del listado y sin costos.
 */
class RawMaterialStockExportController extends Controller
{
    public function __construct(
        private readonly RawMaterialStockService $stock,
        private readonly TimezoneService $timezone,
    ) {}

    public function __invoke(IndexRawMaterialRequest $request): BinaryFileResponse
    {
        return Excel::download(new RawMaterialStockExport(
            rows: $this->stock->countRows((new RawMaterialFilter($request))->apply(RawMaterial::query())),
            header: [
                'scope' => RawMaterialFilter::describe($request->validated()),
                'generated' => $this->timezone->formatPlantDateTime(now()).' · '.$request->user()?->name,
            ],
        ), "existencias-mp-por-lote-{$this->timezone->todayInPlant()}.xlsx");
    }
}
