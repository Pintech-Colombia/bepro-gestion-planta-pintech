<?php

declare(strict_types=1);

use App\Enums\Permission;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FormulaController;
use App\Http\Controllers\Inventory\FinishedInventoryController;
use App\Http\Controllers\Inventory\FinishedInventoryMovementController;
use App\Http\Controllers\Inventory\RawMaterialController;
use App\Http\Controllers\Inventory\RawMaterialKardexExportController;
use App\Http\Controllers\Inventory\RawMaterialMonthlyMovementExportController;
use App\Http\Controllers\Inventory\RawMaterialStockExportController;
use App\Http\Controllers\Inventory\RawMaterialValuationController;
use App\Http\Controllers\Inventory\WarehouseController;
use App\Http\Controllers\InventoryMovementController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PaintDevelopmentRequestController;
use App\Http\Controllers\Pricing\CostController;
use App\Http\Controllers\Pricing\PriceListController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductDocumentController;
use App\Http\Controllers\Production\BatchConsumptionController;
use App\Http\Controllers\Production\LineAdjustmentController;
use App\Http\Controllers\Production\PackagingPlanController;
use App\Http\Controllers\Production\ProductionLabelController;
use App\Http\Controllers\Production\ProductionOrderQrImageController;
use App\Http\Controllers\Production\RemnantConsumptionController;
use App\Http\Controllers\Production\RemnantController;
use App\Http\Controllers\Production\ShrinkWrapController;
use App\Http\Controllers\ProductionOrderController;
use App\Http\Controllers\ProductVariantController;
use App\Http\Controllers\QrCodeController;
use App\Http\Controllers\QuotationController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SalesOrderController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserSignatureController;
use App\Models\PaintDevelopmentRequest;
use App\Models\Quotation;
use App\Models\SalesOrder;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/login')->name('home');

// La página pública del QR vive en su propio dominio: routes/public.php.

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])
        ->middleware('can:'.Permission::DashboardView->value)
        ->name('dashboard');
});

// ============ RUTAS PROTEGIDAS POR PERMISO (docs/MATRIZ_RBAC.md) ============

Route::middleware(['auth', 'verified'])->group(function () {
    // Alertas
    Route::get('alerts', [AlertController::class, 'index'])
        ->middleware('can:'.Permission::AlertsView->value)
        ->name('alerts.index');
    Route::patch('alerts/{alert}/resolve', [AlertController::class, 'resolve'])
        ->middleware('can:'.Permission::AlertsResolve->value)
        ->name('alerts.resolve');

    // Códigos QR
    Route::middleware('can:'.Permission::QrCodesView->value)->group(function () {
        Route::get('qr-codes', [QrCodeController::class, 'index'])->name('qr-codes.index');
        Route::get('qr-codes/{qrCode}', [QrCodeController::class, 'show'])->name('qr-codes.show');
        Route::get('qr-codes/{qrCode}/qr.png', [QrCodeController::class, 'qrImage'])->name('qr-codes.qr-image');
        Route::get('qr-codes/{qrCode}/documents/{document}/download', [QrCodeController::class, 'downloadDocument'])
            ->name('qr-codes.documents.download');
    });
    Route::patch('qr-codes/{qrCode}', [QrCodeController::class, 'update'])
        ->middleware('can:'.Permission::QrCodesUpdate->value)
        ->name('qr-codes.update');
    Route::post('qr-codes/{qrCode}/documents', [QrCodeController::class, 'storeDocument'])
        ->middleware('can:'.Permission::QrCodesManageDocuments->value)
        ->name('qr-codes.documents.store');
    Route::delete('qr-codes/{qrCode}/documents/{document}', [QrCodeController::class, 'destroyDocument'])
        ->middleware('can:'.Permission::QrCodesManageDocuments->value)
        ->name('qr-codes.documents.destroy');

    // Saldos de producción
    Route::get('production/remnants', [RemnantController::class, 'index'])
        ->middleware('can:'.Permission::ProductionRemnantsView->value)
        ->name('production.remnants.index');
    Route::get('production/remnants/{remnant}', [RemnantController::class, 'show'])
        ->middleware('can:'.Permission::ProductionRemnantsView->value)
        ->name('production.remnants.show');
    // Baja y corrección (con nota): cada una deja su movimiento en el historial del saldo.
    Route::post('production/remnants/{remnant}/write-off', [RemnantController::class, 'writeOff'])
        ->middleware('can:'.Permission::ProductionRemnantsAdjust->value)
        ->name('production.remnants.write-off');
    Route::post('production/remnants/{remnant}/correct', [RemnantController::class, 'correct'])
        ->middleware('can:'.Permission::ProductionRemnantsAdjust->value)
        ->name('production.remnants.correct');

    // Termoencogido (3.8): registros inmutables, sin editar ni eliminar.
    Route::prefix('production')->name('production.')->group(function () {
        Route::resource('shrink-wraps', ShrinkWrapController::class)
            ->only(['index', 'create', 'store', 'show'])
            ->middlewareFor(['index', 'show'], 'can:'.Permission::ShrinkWrapsView->value)
            ->middlewareFor(['create', 'store'], 'can:'.Permission::ShrinkWrapsCreate->value);
    });

    // Materias primas
    Route::patch('raw-materials/{raw_material}/reactivate', [RawMaterialController::class, 'reactivate'])
        ->middleware('can:'.Permission::RawMaterialsReactivate->value)
        ->name('raw-materials.reactivate');
    // Además exige `raw_materials.view`, que revisa el request.
    Route::get('raw-materials/{raw_material}/kardex/export-excel', RawMaterialKardexExportController::class)
        ->middleware('can:'.Permission::InventoryMovementsView->value)
        ->name('raw-materials.kardex.export-excel');
    // Existencias por lote, para contar la bodega: con los filtros del listado y sin costos.
    Route::get('raw-materials/stock/export-excel', RawMaterialStockExportController::class)
        ->middleware('can:'.Permission::RawMaterialsView->value)
        ->name('raw-materials.stock.export-excel');
    // Inventario valorizado. Además exige `raw_materials.view`, que revisa el request.
    Route::controller(RawMaterialValuationController::class)
        ->prefix('raw-material-valuation')
        ->name('raw-material-valuation.')
        ->middleware('can:'.Permission::CostsView->value)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('export-excel', 'exportExcel')->name('export-excel');
        });
    Route::resource('raw-materials', RawMaterialController::class)
        ->middlewareFor(['index', 'show'], 'can:'.Permission::RawMaterialsView->value)
        ->middlewareFor(['create', 'store'], 'can:'.Permission::RawMaterialsCreate->value)
        ->middlewareFor(['edit', 'update'], 'can:'.Permission::RawMaterialsEdit->value)
        // Desactiva; el borrado físico dentro exige además raw_materials.delete (tarea 2.7).
        ->middlewareFor('destroy', 'can:'.Permission::RawMaterialsDeactivate->value);

    // Fórmulas
    Route::resource('formulas', FormulaController::class)
        ->middlewareFor(['index', 'show'], 'can:'.Permission::FormulasView->value)
        ->middlewareFor(['create', 'store'], 'can:'.Permission::FormulasCreate->value)
        ->middlewareFor(['edit', 'update'], 'can:'.Permission::FormulasEdit->value)
        ->middlewareFor('destroy', 'can:'.Permission::FormulasDelete->value);
    Route::post('formulas/{formula}/activate', [FormulaController::class, 'activate'])
        ->middleware('can:'.Permission::FormulasActivate->value)
        ->name('formulas.activate');
    Route::post('formulas/{formula}/deactivate', [FormulaController::class, 'deactivate'])
        ->middleware('can:'.Permission::FormulasActivate->value)
        ->name('formulas.deactivate');
    Route::post('formulas/{formula}/price-reference', [FormulaController::class, 'priceReference'])
        ->middleware('can:'.Permission::FormulasActivate->value)
        ->name('formulas.price-reference');

    // Bodegas
    Route::get('warehouses/{warehouse}/assign-users', [WarehouseController::class, 'assignUsersPage'])
        ->middleware('can:'.Permission::WarehousesAssignUsers->value)
        ->name('warehouses.assign-users.form');
    Route::post('warehouses/{warehouse}/assign-users', [WarehouseController::class, 'assignUsers'])
        ->middleware('can:'.Permission::WarehousesAssignUsers->value)
        ->name('warehouses.assign-users');
    Route::resource('warehouses', WarehouseController::class)
        ->middlewareFor(['index', 'show'], 'can:'.Permission::WarehousesView->value)
        ->middlewareFor(['create', 'store'], 'can:'.Permission::WarehousesCreate->value)
        ->middlewareFor(['edit', 'update'], 'can:'.Permission::WarehousesEdit->value)
        ->middlewareFor('destroy', 'can:'.Permission::WarehousesDelete->value);

    // Clientes
    Route::get('clients', [ClientController::class, 'index'])
        ->middleware('can:'.Permission::ClientsView->value)
        ->name('clients.index');
    Route::get('clients/create', [ClientController::class, 'create'])
        ->middleware('can:'.Permission::ClientsCreate->value)
        ->name('clients.create');
    Route::post('clients', [ClientController::class, 'store'])
        ->middleware('can:'.Permission::ClientsCreate->value)
        ->name('clients.store');
    // Cliente nuevo desde un formulario (la cotización): responde JSON con el cliente creado.
    Route::post('clients/quick', [ClientController::class, 'quickStore'])
        ->middleware('can:'.Permission::ClientsCreate->value)
        ->name('clients.quick-store');
    Route::get('clients/{client}/edit', [ClientController::class, 'edit'])
        ->middleware('can:'.Permission::ClientsEdit->value)
        ->name('clients.edit');
    Route::put('clients/{client}', [ClientController::class, 'update'])
        ->middleware('can:'.Permission::ClientsEdit->value)
        ->name('clients.update');
    Route::delete('clients/{client}', [ClientController::class, 'destroy'])
        ->middleware('can:'.Permission::ClientsDelete->value)
        ->name('clients.destroy');

    // Productos, presentaciones y documentos
    Route::resource('products', ProductController::class)
        ->middlewareFor(['index', 'show'], 'can:'.Permission::ProductsView->value)
        ->middlewareFor(['create', 'store'], 'can:'.Permission::ProductsCreate->value)
        ->middlewareFor(['edit', 'update'], 'can:'.Permission::ProductsEdit->value)
        ->middlewareFor('destroy', 'can:'.Permission::ProductsDelete->value);
    // scopeBindings: la presentación se busca dentro del producto de la URL (404 si es de otro producto).
    Route::middleware('can:'.Permission::ProductsManageVariants->value)->scopeBindings()->group(function () {
        Route::post('products/{product}/variants', [ProductVariantController::class, 'store'])->name('products.variants.store');
        Route::patch('products/{product}/variants/{variant}', [ProductVariantController::class, 'update'])->name('products.variants.update');
        Route::delete('products/{product}/variants/{variant}', [ProductVariantController::class, 'destroy'])->name('products.variants.destroy');
    });
    Route::post('products/{product}/documents', [ProductDocumentController::class, 'store'])
        ->middleware('can:'.Permission::ProductsManageDocuments->value)
        ->name('products.documents.store');
    Route::delete('product-documents/{document}', [ProductDocumentController::class, 'destroy'])
        ->middleware('can:'.Permission::ProductsManageDocuments->value)
        ->name('products.documents.destroy');
    Route::get('product-documents/{document}/download', [ProductDocumentController::class, 'download'])
        ->middleware('can:'.Permission::ProductsDownloadDocuments->value)
        ->name('products.documents.download');

    // Compras y salidas de cada MP en un mes, para contabilidad. Además exige `raw_materials.view`, que revisa el request.
    Route::get('inventory-movements/monthly/export-excel', RawMaterialMonthlyMovementExportController::class)
        ->middleware('can:'.Permission::InventoryMovementsView->value)
        ->name('inventory-movements.monthly.export-excel');
    // Movimientos de materia prima (inmutables: sin editar ni borrar)
    Route::resource('inventory-movements', InventoryMovementController::class)
        ->only(['index', 'store', 'show'])
        ->middlewareFor(['index', 'show'], 'can:'.Permission::InventoryMovementsView->value)
        ->middlewareFor('store', 'can:'.Permission::InventoryMovementsCreate->value);

    // Costos (solo lectura; el margen se edita en la lista de precios)
    Route::get('/admin/costs', [CostController::class, 'index'])
        ->middleware('can:'.Permission::CostsView->value)
        ->name('admin.costs.index');

    // Listas de precios
    Route::get('/prices', [PriceListController::class, 'index'])
        ->middleware('can:'.Permission::PriceListsView->value)
        ->name('prices.index');
    Route::patch('/prices/{product}/margin', [PriceListController::class, 'updateMargin'])
        ->middleware('can:'.Permission::CostsUpdate->value)
        ->name('prices.margin.update');
    Route::post('/prices/{product}/preview-margin', [PriceListController::class, 'previewMargin'])
        ->middleware(['throttle:price-list-preview-margin', 'can:'.Permission::CostsUpdate->value])
        ->name('prices.margin.preview');

    // Usuarios
    Route::get('users/{user}/signature', UserSignatureController::class)
        ->middleware('can:viewSignature,user')
        ->name('users.signature');
    Route::put('users/{user}/password', [UserController::class, 'updatePassword'])
        ->middleware('can:'.Permission::UsersEdit->value)
        ->name('users.password.update');
    Route::resource('users', UserController::class)
        ->except(['show'])
        ->middlewareFor('index', 'can:'.Permission::UsersView->value)
        ->middlewareFor(['create', 'store'], 'can:'.Permission::UsersCreate->value)
        ->middlewareFor(['edit', 'update'], 'can:'.Permission::UsersEdit->value)
        ->middlewareFor('destroy', 'can:'.Permission::UsersDelete->value);

    // Roles (los del sistema, en solo lectura: RolePolicy)
    Route::resource('roles', RoleController::class)
        ->middlewareFor(['index', 'show'], 'can:'.Permission::RolesView->value)
        ->middlewareFor(['create', 'store'], 'can:'.Permission::RolesCreate->value)
        ->middlewareFor(['edit', 'update'], ['can:'.Permission::RolesEdit->value, 'can:update,role'])
        ->middlewareFor('destroy', ['can:'.Permission::RolesDelete->value, 'can:delete,role']);

    // Auditoría
    Route::get('/admin/audit-logs', [AuditLogController::class, 'index'])
        ->middleware('can:'.Permission::AuditLogsView->value)
        ->name('audit-logs.index');

    // Cotizaciones (listado y detalle: la policy decide propias o todas)
    Route::get('quotations', [QuotationController::class, 'index'])
        ->middleware('can:viewAny,'.Quotation::class)
        ->name('quotations.index');
    Route::get('quotations/create', [QuotationController::class, 'create'])
        ->middleware('can:'.Permission::QuotationsCreate->value)
        ->name('quotations.create');
    Route::post('quotations', [QuotationController::class, 'store'])
        ->middleware('can:'.Permission::QuotationsCreate->value)
        ->name('quotations.store');
    // Vista previa de precios del formulario: el front no calcula dinero (PR 4b de la auditoría 3.6).
    Route::post('quotations/preview-pricing', [QuotationController::class, 'previewPricing'])
        ->middleware(['throttle:quotation-preview-pricing', 'can:'.Permission::QuotationsCreate->value])
        ->name('quotations.preview-pricing');
    Route::post('quotations/{quotation}/preview-pricing', [QuotationController::class, 'previewPricing'])
        ->middleware(['throttle:quotation-preview-pricing', 'can:'.Permission::QuotationsEdit->value, 'can:update,quotation'])
        ->name('quotations.edit-preview-pricing');
    Route::get('quotations/{quotation}', [QuotationController::class, 'show'])
        ->middleware('can:view,quotation')
        ->name('quotations.show');
    Route::get('quotations/{quotation}/edit', [QuotationController::class, 'edit'])
        ->middleware(['can:'.Permission::QuotationsEdit->value, 'can:update,quotation'])
        ->name('quotations.edit');
    Route::put('quotations/{quotation}', [QuotationController::class, 'update'])
        ->middleware(['can:'.Permission::QuotationsEdit->value, 'can:update,quotation'])
        ->name('quotations.update');
    Route::patch('quotations/{quotation}/status', [QuotationController::class, 'updateStatus'])
        ->middleware(['can:'.Permission::QuotationsUpdateStatus->value, 'can:updateStatus,quotation'])
        ->name('quotations.update-status');
    Route::post('quotations/{quotation}/convert-to-order', [QuotationController::class, 'convertToOrder'])
        ->middleware(['can:'.Permission::QuotationsConvertToOrder->value, 'can:convertToOrder,quotation'])
        ->name('quotations.convert-to-order');
    Route::get('quotations/{quotation}/export-pdf', [QuotationController::class, 'exportPdf'])
        ->middleware(['can:'.Permission::QuotationsExportPdf->value, 'can:exportPdf,quotation'])
        ->name('quotations.export-pdf');

    // Desarrollo de pinturas (listado y detalle: la policy decide propias o todas)
    Route::get('paint-development-requests', [PaintDevelopmentRequestController::class, 'index'])
        ->middleware('can:viewAny,'.PaintDevelopmentRequest::class)
        ->name('paint-development-requests.index');
    Route::get('paint-development-requests/create', [PaintDevelopmentRequestController::class, 'create'])
        ->middleware('can:'.Permission::PaintDevelopmentRequestsCreate->value)
        ->name('paint-development-requests.create');
    Route::post('paint-development-requests', [PaintDevelopmentRequestController::class, 'store'])
        ->middleware('can:'.Permission::PaintDevelopmentRequestsCreate->value)
        ->name('paint-development-requests.store');
    Route::get('paint-development-requests/{paintDevelopmentRequest}', [PaintDevelopmentRequestController::class, 'show'])
        ->middleware('can:view,paintDevelopmentRequest')
        ->name('paint-development-requests.show');
    Route::get('paint-development-requests/{paintDevelopmentRequest}/edit', [PaintDevelopmentRequestController::class, 'edit'])
        ->middleware(['can:'.Permission::PaintDevelopmentRequestsEdit->value, 'can:update,paintDevelopmentRequest'])
        ->name('paint-development-requests.edit');
    Route::put('paint-development-requests/{paintDevelopmentRequest}', [PaintDevelopmentRequestController::class, 'update'])
        ->middleware(['can:'.Permission::PaintDevelopmentRequestsEdit->value, 'can:update,paintDevelopmentRequest'])
        ->name('paint-development-requests.update');
    Route::patch('paint-development-requests/{paintDevelopmentRequest}/submit', [PaintDevelopmentRequestController::class, 'submit'])
        ->middleware(['can:'.Permission::PaintDevelopmentRequestsSubmit->value, 'can:submit,paintDevelopmentRequest'])
        ->name('paint-development-requests.submit');
    Route::patch('paint-development-requests/{paintDevelopmentRequest}/status', [PaintDevelopmentRequestController::class, 'updateStatus'])
        ->middleware(['can:'.Permission::PaintDevelopmentRequestsUpdateStatus->value, 'can:updateStatus,paintDevelopmentRequest'])
        ->name('paint-development-requests.update-status');
    Route::get('paint-development-requests/{paintDevelopmentRequest}/export-pdf', [PaintDevelopmentRequestController::class, 'exportPdf'])
        ->middleware(['can:'.Permission::PaintDevelopmentRequestsExportPdf->value, 'can:exportPdf,paintDevelopmentRequest'])
        ->name('paint-development-requests.export-pdf');

    // Pedidos de venta (listado y detalle: la policy decide propios o todos)
    Route::get('sales-orders', [SalesOrderController::class, 'index'])
        ->middleware('can:viewAny,'.SalesOrder::class)
        ->name('sales-orders.index');
    Route::get('sales-orders/create', [SalesOrderController::class, 'create'])
        ->middleware('can:'.Permission::SalesOrdersCreate->value)
        ->name('sales-orders.create');
    Route::post('sales-orders', [SalesOrderController::class, 'store'])
        ->middleware('can:'.Permission::SalesOrdersCreate->value)
        ->name('sales-orders.store');
    Route::get('sales-orders/{sales_order}', [SalesOrderController::class, 'show'])
        ->middleware('can:view,sales_order')
        ->name('sales-orders.show');
    // Datos y líneas del pedido: la policy decide (`sales_orders.edit`, o `edit_own` en los propios antes de aprobar).
    Route::patch('sales-orders/{sales_order}', [SalesOrderController::class, 'update'])
        ->middleware('can:update,sales_order')
        ->name('sales-orders.update');
    // Líneas del pedido (producto, presentación, cantidad, color): mismos estados y permiso que editar sus datos.
    Route::get('sales-orders/{sales_order}/items/edit', [SalesOrderController::class, 'editItems'])
        ->middleware('can:update,sales_order')
        ->name('sales-orders.items.edit');
    Route::put('sales-orders/{sales_order}/items', [SalesOrderController::class, 'updateItems'])
        ->middleware('can:update,sales_order')
        ->name('sales-orders.items.update');
    Route::patch('sales-orders/{sales_order}/status', [SalesOrderController::class, 'updateStatus'])
        ->middleware(['can:'.Permission::SalesOrdersUpdateStatus->value, 'can:updateStatus,sales_order'])
        ->name('sales-orders.update-status');
    Route::post('sales-orders/{sales_order}/approve', [SalesOrderController::class, 'approve'])
        ->middleware(['can:'.Permission::SalesOrdersApprove->value, 'can:approve,sales_order'])
        ->name('sales-orders.approve');
    Route::post('sales-orders/{sales_order}/hold', [SalesOrderController::class, 'hold'])
        ->middleware(['can:'.Permission::SalesOrdersApprove->value, 'can:hold,sales_order'])
        ->name('sales-orders.hold');

    // Órdenes de producción (cada habilidad combina permiso y estado en ProductionOrderPolicy)
    Route::get('production-orders', [ProductionOrderController::class, 'index'])
        ->middleware('can:'.Permission::ProductionOrdersView->value)
        ->name('production-orders.index');
    Route::get('production-orders/create', [ProductionOrderController::class, 'create'])
        ->middleware('can:'.Permission::ProductionOrdersCreate->value)
        ->name('production-orders.create');
    Route::post('production-orders', [ProductionOrderController::class, 'store'])
        ->middleware('can:'.Permission::ProductionOrdersCreate->value)
        ->name('production-orders.store');
    Route::get('production-orders/{production_order}/edit', [ProductionOrderController::class, 'edit'])
        ->middleware('can:'.Permission::ProductionOrdersCreate->value)
        ->name('production-orders.edit');
    Route::put('production-orders/{production_order}', [ProductionOrderController::class, 'update'])
        ->middleware('can:'.Permission::ProductionOrdersCreate->value)
        ->name('production-orders.update');
    Route::get('production-orders/{production_order}', [ProductionOrderController::class, 'show'])
        ->middleware('can:'.Permission::ProductionOrdersView->value)
        ->name('production-orders.show');
    // La imagen del QR de la tarjeta de la OP: con el permiso de ver la OP, no el de Códigos QR, y del mismo dominio del
    // ERP para que «Descargar QR» descargue (los navegadores ignoran `download` entre dominios).
    Route::get('production-orders/{production_order}/qr.png', ProductionOrderQrImageController::class)
        ->middleware('can:'.Permission::ProductionOrdersView->value)
        ->name('production-orders.qr-image');
    Route::get('production-orders/{production_order}/export-pdf', [ProductionOrderController::class, 'exportPdf'])
        ->middleware('can:'.Permission::ProductionOrdersExport->value)
        ->name('production-orders.export-pdf');
    Route::get('production-orders/{production_order}/export-excel', [ProductionOrderController::class, 'exportExcel'])
        ->middleware('can:'.Permission::ProductionOrdersExport->value)
        ->name('production-orders.export-excel');
    Route::post('production-orders/{production_order}/start', [ProductionOrderController::class, 'startProduction'])
        ->middleware('can:'.Permission::ProductionOrdersOperate->value)
        ->name('production-orders.start');
    Route::post('production-orders/{production_order}/submit-for-review', [ProductionOrderController::class, 'submitForReview'])
        ->middleware('can:'.Permission::ProductionOrdersSubmitForReview->value)
        ->name('production-orders.submit-for-review');
    Route::post('production-orders/{production_order}/reject-review', [ProductionOrderController::class, 'rejectReview'])
        ->middleware('can:'.Permission::ProductionOrdersRejectReview->value)
        ->name('production-orders.reject-review');
    Route::post('production-orders/{production_order}/complete', [ProductionOrderController::class, 'complete'])
        ->middleware('can:'.Permission::ProductionOrdersComplete->value)
        ->name('production-orders.complete');
    Route::post('production-orders/{production_order}/cancel', [ProductionOrderController::class, 'cancel'])
        ->middleware('can:'.Permission::ProductionOrdersCancel->value)
        ->name('production-orders.cancel');
    Route::patch('production-orders/{production_order}/color', [ProductionOrderController::class, 'updateColor'])
        ->middleware('can:'.Permission::ProductionOrdersCreate->value)
        ->name('production-orders.update-color');
    Route::post('production-orders/{production_order}/preview-costs', [ProductionOrderController::class, 'previewCosts'])
        ->middleware(['throttle:production-preview-costs', 'can:'.Permission::CostsView->value])
        ->name('production-orders.preview-costs');
    Route::get('production-orders/{production_order}/packaging-plans/{plan}/labels', [ProductionLabelController::class, 'print'])
        ->middleware(['throttle:production-labels', 'can:'.Permission::ProductionOrdersPrintLabels->value])
        ->name('production-orders.packaging-plans.labels');
    Route::middleware('can:'.Permission::ProductionOrdersOperate->value)->group(function () {
        Route::post('production-orders/{production_order}/line-adjustments', [LineAdjustmentController::class, 'store'])->name('production-orders.line-adjustments.store');
        Route::delete('production-orders/{production_order}/line-adjustments/{adjustment}', [LineAdjustmentController::class, 'destroy'])->name('production-orders.line-adjustments.destroy');
        Route::post('production-orders/{production_order}/packaging-plans', [PackagingPlanController::class, 'store'])->name('production-orders.packaging-plans.store');
        Route::delete('production-orders/{production_order}/packaging-plans/{plan}', [PackagingPlanController::class, 'destroy'])->name('production-orders.packaging-plans.destroy');
        Route::post('production-orders/{production_order}/consume-remnant', [RemnantConsumptionController::class, 'store'])->name('production-orders.consume-remnant');
        Route::delete('production-orders/{production_order}/remnant-consumptions/{consumption}', [RemnantConsumptionController::class, 'destroy'])->name('production-orders.remnant-consumptions.destroy');
        Route::post('production-orders/{production_order}/batch-consumptions', [BatchConsumptionController::class, 'store'])->name('production-orders.batch-consumptions.store');
        Route::patch('production-orders/{production_order}/batch-consumptions/{batch_consumption}', [BatchConsumptionController::class, 'update'])->name('production-orders.batch-consumptions.update');
        Route::delete('production-orders/{production_order}/batch-consumptions/{batch_consumption}', [BatchConsumptionController::class, 'destroy'])->name('production-orders.batch-consumptions.destroy');
    });

    // Inventario de producto terminado
    Route::get('finished-inventory', [FinishedInventoryController::class, 'index'])
        ->middleware('can:'.Permission::FinishedInventoryView->value)
        ->name('finished-inventory.index');
    Route::resource('finished-inventory-movements', FinishedInventoryMovementController::class)
        ->only(['index', 'store', 'show'])
        ->middlewareFor(['index', 'show'], 'can:'.Permission::FinishedInventoryMovementsView->value)
        ->middlewareFor('store', 'can:'.Permission::FinishedInventoryMovementsCreate->value);
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('set-current-warehouse', [WarehouseController::class, 'setCurrentWarehouse'])->name('warehouses.set-current');
    // Avisos personales de la campana: cada usuario marca solo los suyos.
    Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    // `whereUuid`: el id es un uuid; sin esto, PostgreSQL rechaza un id con otro formato y la ruta daría 500, no 404.
    Route::post('notifications/{notification}/read', [NotificationController::class, 'read'])
        ->whereUuid('notification')
        ->name('notifications.read');
});

require __DIR__.'/settings.php';
