<?php

declare(strict_types=1);

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\SalesOrders\SalesOrderDecisionLock;
use App\Actions\SalesOrders\SplitSalesOrderRemainder;
use App\Actions\Users\ChangeUserPasswordAction;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Inventory\RawMaterialController;
use App\Http\Controllers\Inventory\WarehouseController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\Production\LineAdjustmentController;
use App\Http\Controllers\Production\PackagingPlanController;
use App\Http\Controllers\ProductVariantController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\UserController;
use App\Models\InventoryMovement;
use App\Services\AlertService;
use App\Services\DecimalCalculator;
use App\Services\FinishedInventoryQueryService;
use App\Services\PaintDevelopmentRequestService;
use App\Services\PriceListService;
use App\Services\Production\ProductionOrderCostSummary;
use App\Services\Production\ProductionOrderLock;
use App\Services\QuotationService;
use App\Services\TimezoneService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request as RequestFacade;
use Illuminate\Support\Facades\Session;

/*
 * Las reglas de docs/ARQUITECTURA.md que se pueden vigilar. Las listas son código anterior a la regla: no son ejemplo a
 * seguir y solo pueden bajar. Una clase corregida sale de su lista (el último test falla si se queda); agregar una es
 * cambiar la regla, y va primero en el documento. Las permanentes dicen por qué.
 */

const SERVICES_CALLING_ACTIONS = [
    QuotationService::class,
    ProductionOrderCostSummary::class,
];

const SERVICES_USING_HTTP = [
    PriceListService::class,
    FinishedInventoryQueryService::class,
];

const CLASSES_READING_REQUEST = [
    ChangeUserPasswordAction::class,
    PaintDevelopmentRequestService::class,
    // Permanente: el aviso en pantalla de una alerta nueva va en la sesión. Pregunta antes si la hay, y en la cola no hace
    // nada.
    AlertService::class,
];

const CONTROLLERS_OPENING_TRANSACTIONS = [
    ProductController::class,
    ProductVariantController::class,
    RawMaterialController::class,
    WarehouseController::class,
    UserController::class,
    ProfileController::class,
    // Permanente: envuelve el controlador de Fortify, que guarda la contraseña y borra el enlace por separado.
    NewPasswordController::class,
];

const CONTROLLERS_LOCKING_ORDERS = [
    PackagingPlanController::class,
    LineAdjustmentController::class,
];

const ACTIONS_WITHOUT_SUFFIX = [
    SalesOrderDecisionLock::class,
    SplitSalesOrderRemainder::class,
    // Permanentes: Fortify publica estas dos clases con su nombre.
    CreateNewUser::class,
    ResetUserPassword::class,
];

// No es código por corregir: estos dos solo calculan, y un modelo los puede usar.
const SERVICES_ALLOWED_IN_MODELS = [
    DecimalCalculator::class,
    TimezoneService::class,
];

// Permanente, y solo para AlertService: el aviso de sustancia controlada sale sin importar quién mueva el inventario.
const MODELS_USING_ALERTS = [
    InventoryMovement::class,
];

arch('un Service no llama Actions')
    ->expect('App\Services')
    ->not->toUse('App\Actions')
    ->ignoring(SERVICES_CALLING_ACTIONS);

arch('un Service no depende de la capa HTTP')
    ->expect('App\Services')
    ->not->toUse('App\Http')
    ->ignoring(SERVICES_USING_HTTP);

arch('una Action no depende de la capa HTTP')
    ->expect('App\Actions')
    ->not->toUse(['App\Http', 'Inertia\Inertia']);

// Una regla por carpeta: con `expect([A, B])->not->toUse(...)`, Pest la da por buena si una sola de las dos la cumple.
foreach (['App\Actions', 'App\Services'] as $layer) {
    arch("{$layer} no lee la petición ni la sesión")
        ->expect($layer)
        ->not->toUse(['request', 'auth', 'session', Request::class, RequestFacade::class, Auth::class, Session::class])
        ->ignoring(CLASSES_READING_REQUEST);
}

arch('un controlador no abre transacciones')
    ->expect('App\Http\Controllers')
    ->not->toUse(DB::class)
    ->ignoring(CONTROLLERS_OPENING_TRANSACTIONS);

arch('un controlador no bloquea la OP')
    ->expect('App\Http\Controllers')
    ->not->toUse(ProductionOrderLock::class)
    ->ignoring(CONTROLLERS_LOCKING_ORDERS);

arch('un modelo no usa Actions ni la capa HTTP')
    ->expect('App\Models')
    ->not->toUse(['App\Actions', 'App\Http']);

arch('un modelo solo usa los Services que calculan')
    ->expect('App\Models')
    ->not->toUse('App\Services')
    ->ignoring([...SERVICES_ALLOWED_IN_MODELS, ...MODELS_USING_ALERTS]);

arch('InventoryMovement solo suma AlertService')
    ->expect(InventoryMovement::class)
    ->not->toUse('App\Services')
    ->ignoring([...SERVICES_ALLOWED_IN_MODELS, AlertService::class]);

arch('un Job no depende de la capa HTTP')
    ->expect('App\Jobs')
    ->not->toUse('App\Http');

arch('una clase de Actions termina en Action')
    ->expect('App\Actions')
    ->classes()
    ->toHaveSuffix('Action')
    ->ignoring(ACTIONS_WITHOUT_SUFFIX);

test('una excepción que ya no hace falta sale de su lista', function (string $class, string $pattern): void {
    expect(class_exists($class))->toBeTrue("{$class} ya no existe: quítala de la lista.");

    $source = file_get_contents((string) (new ReflectionClass($class))->getFileName());

    expect(preg_match($pattern, (string) $source))->toBe(1, "{$class} ya cumple la regla: quítala de la lista.");
})->with(function (): iterable {
    $lists = [
        'llama Actions' => [SERVICES_CALLING_ACTIONS, '/^use App\\\\Actions\\\\/m'],
        'usa HTTP' => [SERVICES_USING_HTTP, '/^use App\\\\Http\\\\/m'],
        'lee la petición' => [CLASSES_READING_REQUEST, '/(?<![\w>:$\\\\])(request|auth|session)\(/'],
        'abre transacciones' => [CONTROLLERS_OPENING_TRANSACTIONS, '/\bDB::/'],
        'bloquea la OP' => [CONTROLLERS_LOCKING_ORDERS, '/^use App\\\\Services\\\\Production\\\\ProductionOrderLock;/m'],
        'usa AlertService' => [MODELS_USING_ALERTS, '/^use App\\\\Services\\\\AlertService;/m'],
        'sin sufijo' => [ACTIONS_WITHOUT_SUFFIX, '/^class \w+(?<!Action)\b/m'],
    ];

    foreach ($lists as $reason => [$classes, $pattern]) {
        foreach ($classes as $class) {
            yield class_basename($class)." {$reason}" => [$class, $pattern];
        }
    }
});
