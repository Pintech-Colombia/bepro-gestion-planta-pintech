<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Filters\AuditLogFilter;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\IndexAuditLogRequest;
use App\Services\Audit\AuditLogPresenter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Activitylog\Models\Activity;

class AuditLogController extends Controller
{
    public function __construct(private readonly AuditLogPresenter $presenter) {}

    public function index(IndexAuditLogRequest $request): Response
    {
        // `latest('id')` desempata: sin él la paginación puede repetir o saltarse registros.
        $baseQuery = Activity::with('causer')->latest()->latest('id');

        $logs = (new AuditLogFilter($request))
            ->apply($baseQuery)
            ->paginate(20)
            ->onEachSide(1)
            ->withQueryString();

        $logs->setCollection($this->presenter->present($logs->getCollection()));

        return Inertia::render('Admin/AuditLogs/Index', [
            'logs' => $logs,
            'filters' => $request->validated(),
            'options' => [
                'logNames' => $this->options('audit.modules'),
                'events' => $this->options('audit.events'),
            ],
        ]);
    }

    /**
     * Las opciones salen de `lang/es/audit.php` y no de `activity_logs`: leer los valores distintos de la tabla que más crece
     * la recorría entera en cada carga. `AuditLogLabelsTest` exige que todo módulo y evento auditado tenga su texto ahí.
     * Van por la etiqueta sin tildes: por bytes, «Órdenes de producción» quedaría al final de la lista.
     *
     * @return Collection<int, array{value: string, label: string}>
     */
    private function options(string $key): Collection
    {
        return collect(Lang::get($key))
            ->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])
            ->sortBy(fn (array $option): string => Str::lower(Str::ascii($option['label'])))
            ->values();
    }
}
