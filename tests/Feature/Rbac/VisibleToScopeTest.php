<?php

declare(strict_types=1);

use App\Enums\PaintDevelopmentRequestStatus;
use App\Enums\Permission;
use App\Enums\QuotationStatus;
use App\Enums\SalesOrderStatus;
use App\Enums\SystemRole;
use App\Models\Client;
use App\Models\PaintDevelopmentRequest;
use App\Models\Quotation;
use App\Models\SalesOrder;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

/**
 * scopeVisibleTo (Quotation, SalesOrder, PaintDevelopmentRequest): con view_all ve todo, con view_own
 * solo lo propio, y sin usuario no debe ver nada — nunca "todo" (docs/MATRIZ_RBAC.md §8.7). El scope solo se invoca hoy detrás de 'auth', así que esto es una prueba de
 * defensa en profundidad: protege contra un futuro uso del scope desde un job o comando sin usuario.
 */
beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);

    $client = Client::factory()->create();
    $owner = User::factory()->create();
    $someoneElse = User::factory()->create();

    Quotation::factory()->create(['client_id' => $client->id, 'created_by' => $owner->id]);
    Quotation::factory()->create(['client_id' => $client->id, 'created_by' => $someoneElse->id]);

    SalesOrder::factory()->create(['client_id' => $client->id, 'created_by' => $owner->id]);
    SalesOrder::factory()->create(['client_id' => $client->id, 'created_by' => $someoneElse->id]);

    PaintDevelopmentRequest::factory()->create(['created_by' => $owner->id]);
    PaintDevelopmentRequest::factory()->create(['created_by' => $someoneElse->id]);

    $this->owner = $owner;
});

it('no devuelve ningún registro cuando el usuario es null, en los tres modelos con dueño', function (string $model) {
    expect($model::query()->visibleTo(null)->count())->toBe(0)
        ->and($model::query()->count())->toBeGreaterThan(0);
})->with([
    'cotizaciones' => [Quotation::class],
    'pedidos' => [SalesOrder::class],
    'desarrollo de pinturas' => [PaintDevelopmentRequest::class],
]);

it('con view_own solo ve los registros propios, en los tres modelos con dueño', function (string $model) {
    expect($model::query()->visibleTo($this->owner)->pluck('created_by')->unique()->all())->toBe([$this->owner->id]);
})->with([
    'cotizaciones' => [Quotation::class],
    'pedidos' => [SalesOrder::class],
    'desarrollo de pinturas' => [PaintDevelopmentRequest::class],
]);

it('con view_all ve todos los registros de cada modelo con dueño', function () {
    $manager = userWithRole(SystemRole::Admin);

    expect(Quotation::query()->visibleTo($manager)->count())->toBe(2)
        ->and(SalesOrder::query()->visibleTo($manager)->count())->toBe(2)
        ->and(PaintDevelopmentRequest::query()->visibleTo($manager)->count())->toBe(2);
});

// La acción, no solo la lista: quien tiene el permiso pero solo ve lo suyo no toca el registro de otro por su dirección.
it('con view_own y el permiso de la acción, actúa sobre lo propio y recibe 403 en lo ajeno', function (
    string $model,
    BackedEnum $status,
    Permission $viewOwn,
    Permission $action,
    string $method,
    string $route,
) {
    $user = userWithPermissions([$viewOwn, $action]);
    $record = fn (User $creator) => $model::factory()->create(['created_by' => $creator->id, 'status' => $status]);
    $this->actingAs($user);

    $this->{$method}(route($route, $record($this->owner)))->assertForbidden();
    // Sin datos: lo propio pasa el permiso y llega a la validación o a la acción.
    expect($this->{$method}(route($route, $record($user)))->status())->toBeIn([200, 302]);
})->with([
    'abrir la edición de una cotización' => [Quotation::class, QuotationStatus::Draft, Permission::QuotationsViewOwn, Permission::QuotationsEdit, 'get', 'quotations.edit'],
    'editar una cotización' => [Quotation::class, QuotationStatus::Draft, Permission::QuotationsViewOwn, Permission::QuotationsEdit, 'put', 'quotations.update'],
    'cambiar el estado de una cotización' => [Quotation::class, QuotationStatus::Draft, Permission::QuotationsViewOwn, Permission::QuotationsUpdateStatus, 'patch', 'quotations.update-status'],
    'abrir la edición de una solicitud' => [PaintDevelopmentRequest::class, PaintDevelopmentRequestStatus::Draft, Permission::PaintDevelopmentRequestsViewOwn, Permission::PaintDevelopmentRequestsEdit, 'get', 'paint-development-requests.edit'],
    'editar una solicitud' => [PaintDevelopmentRequest::class, PaintDevelopmentRequestStatus::Draft, Permission::PaintDevelopmentRequestsViewOwn, Permission::PaintDevelopmentRequestsEdit, 'put', 'paint-development-requests.update'],
    'enviar una solicitud' => [PaintDevelopmentRequest::class, PaintDevelopmentRequestStatus::Draft, Permission::PaintDevelopmentRequestsViewOwn, Permission::PaintDevelopmentRequestsSubmit, 'patch', 'paint-development-requests.submit'],
    'descargar una solicitud' => [PaintDevelopmentRequest::class, PaintDevelopmentRequestStatus::Draft, Permission::PaintDevelopmentRequestsViewOwn, Permission::PaintDevelopmentRequestsExportPdf, 'get', 'paint-development-requests.export-pdf'],
    'cambiar el estado de una solicitud' => [PaintDevelopmentRequest::class, PaintDevelopmentRequestStatus::Draft, Permission::PaintDevelopmentRequestsViewOwn, Permission::PaintDevelopmentRequestsUpdateStatus, 'patch', 'paint-development-requests.update-status'],
    'aprobar un pedido' => [SalesOrder::class, SalesOrderStatus::PendingApproval, Permission::SalesOrdersViewOwn, Permission::SalesOrdersApprove, 'post', 'sales-orders.approve'],
    'retener un pedido' => [SalesOrder::class, SalesOrderStatus::PendingApproval, Permission::SalesOrdersViewOwn, Permission::SalesOrdersApprove, 'post', 'sales-orders.hold'],
    'cambiar el estado de un pedido' => [SalesOrder::class, SalesOrderStatus::Pending, Permission::SalesOrdersViewOwn, Permission::SalesOrdersUpdateStatus, 'patch', 'sales-orders.update-status'],
]);
