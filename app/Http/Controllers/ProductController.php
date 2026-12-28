<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Shared\DeleteUnusedRecordAction;
use App\Enums\Permission;
use App\Enums\QrDocumentType;
use App\Enums\RawMaterialType;
use App\Filters\ProductFilter;
use App\Http\Requests\Products\IndexProductRequest;
use App\Http\Requests\Products\ShowProductRequest;
use App\Http\Requests\Products\StoreProductRequest;
use App\Http\Requests\Products\UpdateProductRequest;
use App\Models\Formula;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductDocument;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\UnitOfMeasure;
use App\Services\DeactivationGuardService;
use App\Services\DecimalCalculator;
use App\Services\ProductionCostRecalculationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProductController extends Controller
{
    public function __construct(
        private readonly ProductionCostRecalculationService $productionCostRecalculationService,
        private readonly DecimalCalculator $calculator,
        private readonly DeactivationGuardService $deactivationGuard,
        private readonly DeleteUnusedRecordAction $deleteUnused,
    ) {}

    public function index(IndexProductRequest $request): Response
    {
        $canViewCosts = $request->user()?->can(Permission::CostsView->value) ?? false;

        $products = (new ProductFilter($request))
            ->apply(Product::query())
            ->with(['category:id,name', 'unitOfMeasure:id,name,symbol'])
            ->latest('id')
            ->paginate(15)
            ->onEachSide(1)
            ->withQueryString()
            ->through(fn (Product $product) => [
                'id' => $product->id,
                'name' => $product->name,
                'is_active' => $product->is_active,
                ...($canViewCosts ? ['current_price' => $product->current_price] : []),
                'category' => $product->category ? [
                    'id' => $product->category->id,
                    'name' => $product->category->name,
                ] : null,
                'unit_of_measure' => $product->unitOfMeasure ? [
                    'id' => $product->unitOfMeasure->id,
                    'name' => $product->unitOfMeasure->name,
                    'symbol' => $product->unitOfMeasure->symbol,
                ] : null,
                'can' => [
                    'view' => Gate::allows('view', $product),
                    'update' => Gate::allows('update', $product),
                    'delete' => Gate::allows('delete', $product),
                ],
            ]);

        return Inertia::render('Products/Index', [
            'products' => $products,
            'filters' => $request->validated(),
            'can' => [
                'create' => Gate::allows('create', Product::class),
                'managePrices' => Gate::allows(Permission::CostsUpdate->value),
            ],
        ]);
    }

    public function create(): Response
    {
        $this->authorize('create', Product::class);

        return Inertia::render('Products/Create', [
            'categories' => ProductCategory::query()->selectable()->select('id', 'name')->orderBy('name')->get(),
            'units' => $this->productUnits(),
            'can' => [
                'managePrices' => Gate::allows(Permission::CostsUpdate->value),
            ],
        ]);
    }

    public function store(StoreProductRequest $request): RedirectResponse
    {
        $this->authorize('create', Product::class);

        $validated = $request->validated();

        if (! Gate::allows(Permission::CostsUpdate->value)) {
            $validated['cif_percentage'] = '0';
            $validated['price_threshold'] = '0';
        }

        Product::create($validated);

        Inertia::flash('success', __('Producto creado exitosamente.'));

        return redirect()->route('products.index');
    }

    public function show(ShowProductRequest $request, Product $product): Response
    {
        $user = $request->user();
        $canViewCosts = $user?->can(Permission::CostsView->value) ?? false;
        $canViewFormulas = $user?->can(Permission::FormulasView->value) ?? false;
        $canManageVariants = Gate::allows('manageVariants', $product);

        // Las props pesadas van en closures: al cambiar de pestaña (`only: ['section']`), Inertia no ejecuta sus queries.
        return Inertia::render('Products/Show', [
            'returnTo' => fn (): ?string => $this->resolveReturnTo($request),
            'section' => $request->section($canViewFormulas),
            'hasPriceReferenceFormula' => fn (): bool => $product->priceReferenceFormula()->exists(),
            'product' => fn (): array => $this->productForShow($product, $canViewCosts, $canViewFormulas),
            'can' => fn (): array => [
                'update' => Gate::allows('update', $product),
                'delete' => Gate::allows('delete', $product),
                'manageVariants' => $canManageVariants,
                'manageDocuments' => Gate::allows('manageDocuments', $product),
                'downloadDocuments' => Gate::allows('downloadDocuments', $product),
                'viewCosts' => $canViewCosts,
                'viewFormulas' => $canViewFormulas,
                'createFormulas' => Gate::allows('create', Formula::class),
                'viewFinishedInventory' => $user?->can(Permission::FinishedInventoryView->value) ?? false,
            ],
            'documentTypes' => fn (): array => [
                [
                    'value' => QrDocumentType::TechnicalDataSheet->value,
                    'label' => QrDocumentType::TechnicalDataSheet->label(),
                ],
                [
                    'value' => QrDocumentType::SafetyDataSheet->value,
                    'label' => QrDocumentType::SafetyDataSheet->label(),
                ],
            ],
            // Envases activos, más los inactivos que ya usa alguna presentación: al editarla se muestra el que tiene.
            'rawMaterials' => fn () => $canManageVariants
                ? RawMaterial::query()
                    ->with('category:id,name')
                    // Envases = materias primas cuya categoría es de tipo Envase (antes se deducía del nombre de la categoría).
                    // Todo en un grupo: una condición que se añada después no debe quedar fuera del OR.
                    ->where(fn ($q) => $q
                        ->where(fn ($active) => $active
                            ->where('is_active', true)
                            ->ofType(RawMaterialType::Container))
                        ->orWhereIn('id', $product->variants()->whereNotNull('package_raw_material_id')->select('package_raw_material_id')))
                    ->select('id', 'code', 'category_id', 'is_active')
                    ->get()
                : [],
            // Etiquetas (3.7): las activas de tipo Etiqueta, más las inactivas que ya usa alguna presentación.
            'labelMaterials' => fn () => $canManageVariants
                ? RawMaterial::query()
                    ->where(fn ($q) => $q
                        ->where(fn ($active) => $active
                            ->where('is_active', true)
                            ->ofType(RawMaterialType::Label))
                        ->orWhereIn('id', $product->variants()->whereNotNull('label_raw_material_id')->select('label_raw_material_id')))
                    ->orderBy('code')
                    ->get(['id', 'code', 'is_active'])
                : [],
        ]);
    }

    public function edit(Request $request, Product $product): Response
    {
        $this->authorize('update', $product);

        $canViewCosts = $request->user()?->can(Permission::CostsView->value) ?? false;

        return Inertia::render('Products/Edit', [
            // Array explícito: solo viaja lo que el formulario usa; los costos, CIF y umbral incluidos, solo con costs.view.
            'product' => [
                'id' => $product->id,
                'name' => $product->name,
                'description' => $product->description,
                'category_id' => $product->category_id,
                'unit_of_measure_id' => $product->unit_of_measure_id,
                ...($canViewCosts ? [
                    'current_cost' => $product->current_cost,
                    'current_price' => $product->current_price,
                    'cif_percentage' => $product->cif_percentage,
                    'price_threshold' => $product->price_threshold,
                ] : []),
                'quality_viscosity_lower' => $product->quality_viscosity_lower,
                'quality_viscosity_upper' => $product->quality_viscosity_upper,
                'quality_fineness_lower' => $product->quality_fineness_lower,
                'quality_fineness_upper' => $product->quality_fineness_upper,
                'quality_solids_lower' => $product->quality_solids_lower,
                'quality_solids_upper' => $product->quality_solids_upper,
                // Propiedad física, no costo: viaja sin costs.view.
                'reference_kg_per_product_unit' => $product->reference_kg_per_product_unit,
                'is_active' => $product->is_active,
                'is_for_sale' => $product->is_for_sale,
            ],
            'hasPriceReferenceFormula' => $product->priceReferenceFormula()->exists(),
            'categories' => ProductCategory::query()->selectable([$product->category_id])->select('id', 'name')->orderBy('name')->get(),
            'units' => $this->productUnits([$product->unit_of_measure_id]),
            // Con fórmulas, OP o presentaciones con historial la unidad no cambia (el servidor lo rechaza igual).
            'unitLocked' => $product->unitLocked(),
            'can' => [
                'managePrices' => Gate::allows(Permission::CostsUpdate->value),
                'viewCosts' => $canViewCosts,
                'deactivate' => Gate::allows('deactivate', $product),
            ],
        ]);
    }

    public function update(UpdateProductRequest $request, Product $product): RedirectResponse
    {
        $this->authorize('update', $product);

        $validated = $request->validated();

        $cifChanged = array_key_exists('cif_percentage', $validated)
            && $this->hasDecimalChanged($product->cif_percentage, $validated['cif_percentage'] ?? null);
        $thresholdChanged = array_key_exists('price_threshold', $validated)
            && $this->hasDecimalChanged($product->price_threshold, $validated['price_threshold'] ?? null);

        if (($cifChanged || $thresholdChanged) && ! Gate::allows(Permission::CostsUpdate->value)) {
            abort(403, __('No tienes autorización para modificar los márgenes CIF o umbrales de precio.'));
        }

        $activeChanged = array_key_exists('is_active', $validated)
            && (bool) $validated['is_active'] !== (bool) $product->is_active;

        if ($activeChanged && ! Gate::allows('deactivate', $product)) {
            abort(403, __('No tienes autorización para activar o desactivar productos.'));
        }

        $blocker = DB::transaction(function () use ($product, $validated, $activeChanged): ?string {
            // Con la fila bloqueada, una orden que se crea a la vez espera (CreateProductionOrderAction toma un bloqueo
            // compartido sobre el producto) y no puede colarse entre la comprobación y la desactivación.
            if ($activeChanged) {
                $locked = Product::query()->lockForUpdate()->findOrFail($product->id);
                $blocker = $validated['is_active']
                    ? $this->deactivationGuard->productActivationBlocker($locked)
                    : $this->deactivationGuard->productBlocker($locked);

                if ($blocker !== null) {
                    return $blocker;
                }
            }

            // El request ya lo revisó, pero sin bloqueo: una OP que se crea a la vez toma un bloqueo compartido sobre el
            // producto y espera este, así que lo que llegó antes se ve aquí.
            if (array_key_exists('unit_of_measure_id', $validated)
                && (int) $validated['unit_of_measure_id'] !== $product->unit_of_measure_id
                && Product::query()->lockForUpdate()->findOrFail($product->id)->unitLocked()) {
                throw ValidationException::withMessages(['unit_of_measure_id' => __(Product::UNIT_LOCKED_MESSAGE)]);
            }

            $product->update($validated);

            // El contenido de una presentación está en la unidad del producto: su unidad es siempre la de él.
            if ($product->wasChanged('unit_of_measure_id')) {
                $product->variants()->get()->each->update(['unit_of_measure_id' => $product->unit_of_measure_id]);
            }

            if ($product->wasChanged('cif_percentage') || $product->wasChanged('price_threshold')) {
                // `OrLog`: con productos en su fórmula, una línea que no se puede costear (sin peso, sin costo del producto
                // fuente) no tumba el guardado; queda en el log y se reprecia con el costo que ya tiene.
                $costRecord = $this->productionCostRecalculationService->recalculateForProductOrLog(
                    (int) $product->id,
                    ['cif_or_threshold_changed' => (int) $product->id],
                    forcePriceRefresh: true,
                );

                // Sin fórmula de referencia: el precio del producto y el de sus presentaciones con el costo que ya tiene.
                if ($costRecord === null) {
                    $this->productionCostRecalculationService->repriceProductWithoutFormula($product);
                }
            } elseif ($product->wasChanged(['reference_kg_per_product_unit', 'unit_of_measure_id'])) {
                // El peso de referencia (o el fijo de una unidad de peso) mueve el costo de los productos que lo llevan en
                // su fórmula (P13).
                $this->productionCostRecalculationService->dispatchDependentsOf((int) $product->id);
            }

            return null;
        });

        if ($blocker !== null) {
            Inertia::flash('error', $blocker);

            return back();
        }

        Inertia::flash('success', __('Producto actualizado exitosamente.'));

        return redirect()->route('products.index');
    }

    /**
     * Las unidades que puede tener un producto, con sus kilos por unidad fijos si son de peso: el formulario no pide el
     * peso de referencia en una de ellas.
     *
     * @param  list<int|null>  $keepIds  las inactivas que ya usa el producto
     * @return list<array{id: int, name: string, symbol: string, kg_per_unit: string|null}>
     */
    private function productUnits(array $keepIds = []): array
    {
        return UnitOfMeasure::query()
            ->selectable($keepIds)
            ->select('id', 'name', 'symbol', 'to_kg_conversion')
            ->orderBy('name')
            ->get()
            ->map(fn (UnitOfMeasure $unit): array => $unit->asProductUnit())
            ->all();
    }

    /**
     * Ficha del producto con arrays explícitos (B22): solo viajan los campos que la pantalla usa, y los de costo solo con
     * `costs.view`. Una columna de costo nueva en el modelo no se envía al navegador por accidente.
     *
     * @return array<string, mixed>
     */
    private function productForShow(Product $product, bool $canViewCosts, bool $canViewFormulas): array
    {
        $product->load([
            'category:id,name',
            'unitOfMeasure:id,name,symbol,to_kg_conversion',
            'variants' => fn ($query) => $query->with(['unitOfMeasure:id,name,symbol', 'packageRawMaterial:id,code,current_price', 'labelRawMaterial:id,code,current_price'])->withExists(ProductVariant::HISTORY_RELATIONS)->orderBy('code'),
            'productDocuments' => fn ($query) => $query->latest('id'),
        ]);

        if ($canViewFormulas) {
            $product->load(['formulas' => fn ($query) => $query->with('createdBy:id,name')->orderBy('version', 'desc')]);
        }

        return [
            'id' => $product->id,
            'name' => $product->name,
            'description' => $product->description,
            'is_active' => $product->is_active,
            'is_for_sale' => $product->is_for_sale,
            'category' => $product->category ? ['name' => $product->category->name] : null,
            'unit_of_measure' => $product->unitOfMeasure?->asProductUnit(),
            'quality_viscosity_lower' => $product->quality_viscosity_lower,
            'quality_viscosity_upper' => $product->quality_viscosity_upper,
            'quality_fineness_lower' => $product->quality_fineness_lower,
            'quality_fineness_upper' => $product->quality_fineness_upper,
            'quality_solids_lower' => $product->quality_solids_lower,
            'quality_solids_upper' => $product->quality_solids_upper,
            'reference_kg_per_product_unit' => $product->reference_kg_per_product_unit,
            // current_price es el precio interno (costo × (1 + CIF %)), no el de venta: es costo.
            ...($canViewCosts ? [
                'current_cost' => $product->current_cost,
                'current_price' => $product->current_price,
                'cif_percentage' => $product->cif_percentage,
                'price_threshold' => $product->price_threshold,
                'sales_margin' => $product->sales_margin,
            ] : []),
            'variants' => $product->variants->map(fn (ProductVariant $variant): array => [
                'id' => $variant->id,
                'code' => $variant->code,
                'unit_of_measure_id' => $variant->unit_of_measure_id,
                'presentation_value' => $variant->presentation_value,
                'presentation_label' => $variant->presentation_label,
                'package_raw_material_id' => $variant->package_raw_material_id,
                'label_raw_material_id' => $variant->label_raw_material_id,
                'is_active' => $variant->is_active,
                'content_locked' => $variant->contentLocked(),
                'unit_of_measure' => $variant->unitOfMeasure
                    ? ['name' => $variant->unitOfMeasure->name, 'symbol' => $variant->unitOfMeasure->symbol]
                    : null,
                ...($canViewCosts ? [
                    'current_cost' => $variant->current_cost,
                    'current_price' => $variant->current_price,
                    'unpriced_materials' => $variant->unpricedMaterialCodes(),
                ] : []),
            ])->all(),
            'product_documents' => $product->productDocuments->where('is_current', true)->values()->map(fn (ProductDocument $document): array => [
                'id' => $document->id,
                'document_type' => $document->document_type->value,
                'file_name' => $document->file_name,
                'file_size' => $document->file_size,
                'version' => $document->version,
                // La que vuelve a quedar vigente si se elimina esta (`ProductDocumentService::deleteDocument`).
                'previous_version' => $product->productDocuments
                    ->where('document_type', $document->document_type)
                    ->where('is_current', false)
                    ->max('version'),
                'created_at' => $document->created_at,
            ])->all(),
            ...($canViewFormulas ? [
                'formulas' => $product->formulas->map(fn (Formula $formula): array => [
                    'id' => $formula->id,
                    'version' => $formula->version,
                    'name' => $formula->name,
                    'is_active' => $formula->is_active,
                    'is_price_reference' => $formula->is_price_reference,
                    'notes' => $formula->notes,
                    'created_at' => $formula->created_at,
                    'created_by' => $formula->createdBy ? ['name' => $formula->createdBy->name] : null,
                ])->all(),
            ] : []),
        ];
    }

    private function hasDecimalChanged(string|int|float|null $current, mixed $new): bool
    {
        return ! $this->calculator->sameOrBothNull($current, $new);
    }

    public function destroy(Product $product): RedirectResponse
    {
        $this->authorize('delete', $product);

        // Sus variantes y documentos se van con él si tampoco tienen historial; si algo lo referencia, la clave foránea
        // rechaza el borrado y todo se revierte (docs/POLITICA_ELIMINACION.md §3.1).
        $deleted = $this->deleteUnused->execute($product, function (Product $locked): void {
            $locked->variants()->get()->each->delete();
            $locked->productDocuments()->get()->each->delete();
        });

        if (! $deleted) {
            Inertia::flash('error', __('El producto tiene historial (fórmulas, costos, órdenes, cotizaciones o inventario). Desactívalo en su lugar.'));

            return back();
        }

        Inertia::flash('success', __('Producto eliminado exitosamente.'));

        return redirect()->route('products.index');
    }
}
