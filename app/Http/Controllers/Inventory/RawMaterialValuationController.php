<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inventory;

use App\Enums\Permission;
use App\Exports\RawMaterialValuationExport;
use App\Filters\RawMaterialFilter;
use App\Http\Controllers\Controller;
use App\Http\Requests\RawMaterials\IndexRawMaterialValuationRequest;
use App\Models\RawMaterial;
use App\Models\RawMaterialFamily;
use App\Services\Inventory\RawMaterialValuationService;
use App\Services\TimezoneService;
use App\Support\DownloadFileName;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Inventario valorizado de MP a una fecha, en pantalla y en Excel: los mismos filtros y los mismos números.
 */
class RawMaterialValuationController extends Controller
{
    public function __construct(
        private readonly RawMaterialValuationService $valuation,
        private readonly TimezoneService $timezone,
    ) {}

    public function index(IndexRawMaterialValuationRequest $request): Response
    {
        return Inertia::render('Inventory/RawMaterials/Valuation', [
            'valuation' => $this->valuation->page(
                (new RawMaterialFilter($request))->apply(RawMaterial::query()),
                $request->cutoffDate(),
            ),
            'filters' => $request->validated(),
            'familyOptions' => RawMaterialFamily::options(),
            'can' => [
                'viewKardex' => $request->user()?->can(Permission::InventoryMovementsView->value) ?? false,
            ],
        ]);
    }

    public function exportExcel(IndexRawMaterialValuationRequest $request): BinaryFileResponse
    {
        $date = $request->cutoffDate();

        return Excel::download(new RawMaterialValuationExport(
            valuation: $this->valuation->complete(
                (new RawMaterialFilter($request))->apply(RawMaterial::query()),
                $date,
            ),
            header: [
                'date' => $this->timezone->formatPlantDate($date),
                'scope' => $this->scope($request),
                'generated' => $this->timezone->formatPlantDateTime(now()).' · '.$request->user()?->name,
            ],
        ), DownloadFileName::safe("inventario-valorizado-mp-{$date}.xlsx"));
    }

    /** Qué MP incluye la hoja: con un filtro puesto, el total no es el de todo el inventario y tiene que decirlo. */
    private function scope(IndexRawMaterialValuationRequest $request): string
    {
        $family = $request->validated('family');
        $search = $request->validated('search');

        return implode(' · ', array_filter([
            $family === null ? null : 'Familia '.RawMaterialFamily::query()->whereKey($family)->value('name'),
            $search === null ? null : "Búsqueda «{$search}»",
        ])) ?: 'Todas';
    }
}
