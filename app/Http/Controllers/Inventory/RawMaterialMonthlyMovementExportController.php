<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inventory;

use App\Enums\Permission;
use App\Exports\RawMaterialMonthlyMovementExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\ExportMonthlyMovementRequest;
use App\Services\Inventory\RawMaterialMonthlyMovementService;
use App\Services\TimezoneService;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * El movimiento de MP de un mes en Excel, para contabilidad: las salidas de cada MP ya sumadas y las compras.
 */
class RawMaterialMonthlyMovementExportController extends Controller
{
    public function __construct(
        private readonly RawMaterialMonthlyMovementService $monthlyMovement,
        private readonly TimezoneService $timezone,
    ) {}

    public function __invoke(ExportMonthlyMovementRequest $request): BinaryFileResponse
    {
        $month = $request->month();
        $withCosts = $request->user()?->can(Permission::CostsView->value) ?? false;
        $movement = $this->monthlyMovement->forMonth($month, $withCosts);

        return Excel::download(new RawMaterialMonthlyMovementExport(
            rows: $movement['rows'],
            purchases: $movement['purchases'],
            header: [
                'month' => $movement['label'],
                'period' => sprintf(
                    '%s · %s a %s%s',
                    $movement['label'],
                    $this->timezone->formatPlantDate($movement['from']),
                    $this->timezone->formatPlantDate($movement['to']),
                    $movement['is_open'] ? ' · el mes no ha terminado' : '',
                ),
                'generated' => $this->timezone->formatPlantDateTime(now()).' · '.$request->user()?->name,
            ],
            withCosts: $withCosts,
        ), "movimiento-mp-{$month}.xlsx");
    }
}
