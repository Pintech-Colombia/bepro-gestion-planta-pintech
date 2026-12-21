<?php

declare(strict_types=1);

use App\Enums\AlertType;
use App\Enums\PaintDevelopmentRequestStatus;
use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\Alert;
use App\Models\PaintDevelopmentRequest;
use App\Models\User;
use App\Services\PaintDevelopmentRequestService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);

    $this->comercialUser = User::factory()->create(['email_verified_at' => now()]);
    $this->comercialUser->assignRole(SystemRole::Commercial->value);

    $this->otherComercial = User::factory()->create(['email_verified_at' => now()]);
    $this->otherComercial->assignRole(SystemRole::Commercial->value);

    $this->adminUser = User::factory()->create(['email_verified_at' => now()]);
    $this->adminUser->assignRole('admin');

    $this->produccionUser = User::factory()->create(['email_verified_at' => now()]);
    $this->produccionUser->assignRole(SystemRole::Production->value);
});

function paintDevPayload(array $overrides = []): array
{
    return array_merge([
        'client_name' => 'Cliente Libre S.A.S.',
        'project_name' => 'Proyecto de prueba',
        'responsible' => 'Juan Pérez',
        'city' => 'Bogotá',
        'sample_due_date' => now()->addDays(30)->toDateString(),
        'current_product' => 'Pintura existente X',
        'context_payload' => [
            'sustrato' => 'carbon_steel',
            'estado_superficie' => 'new_unpainted',
            'pintura_existente' => 'no',
            'preparacion' => ['cleaning_degreasing'],
            'exposicion' => ['interior'],
            'agua_humedad' => 'ambient_humidity',
            'ciclos_termicos' => 'no',
        ],
        'performance_payload' => [
            'funcion' => ['anticorrosive'],
            'vida_util' => '5_to_10_years',
            'prioridad' => 'max_protection',
            'color' => 'RAL 7040',
            'brillo' => 'semi_matte',
            'textura' => 'smooth',
            'cubricion' => 'two_coats',
            'retencion' => 'high',
            'indispensable' => 'Adherencia > 1000 psi',
        ],
        'application_payload' => [
            'metodo' => ['airless'],
            'geometria' => 'large_structures',
            'manos' => '2',
            'repinte' => '24 horas',
            'servicio' => '72 horas',
            'antidescuelgue' => 'normal',
            'vehiculo' => 'waterborne',
            'tecnologia' => 'epoxy',
            'componentes' => '2k',
            'ajustador' => 'no',
            'sistema_capas' => 'Imprimante + intermedia + acabado',
        ],
        'specifications_payload' => [
            'secados' => 'Tacto 2h, repinte 24h',
            'estabilidad' => '12 meses a 10–30 °C',
            'presentacion' => ['gallon', 'five_gallons'],
            'consumo' => '300 galones/mes',
            'frecuencia' => 'monthly',
            'meta_competidor' => 'match_performance',
            'costo_objetivo' => '$28.000 COP/kg',
            'cantidad_prueba' => '5 galones',
            'aprobador' => 'Carlos Ruiz',
            'forma_aprobacion' => 'field_trial',
            'criterios_aprobacion' => 'Aprobación por el cliente',
        ],
    ], $overrides);
}

it('allows comercial to create a paint development request', function () {
    $response = $this->actingAs($this->comercialUser)
        ->post(route('paint-development-requests.store'), paintDevPayload());

    $response->assertRedirect();
    $this->assertDatabaseHas('paint_development_requests', [
        'project_name' => 'Proyecto de prueba',
        'status' => PaintDevelopmentRequestStatus::Draft->value,
        'created_by' => $this->comercialUser->id,
    ]);
});

it('allows comercial to view own requests in index', function () {
    PaintDevelopmentRequest::factory()->create([
        'created_by' => $this->comercialUser->id,
        'status' => PaintDevelopmentRequestStatus::Draft,
    ]);

    $response = $this->actingAs($this->comercialUser)
        ->get(route('paint-development-requests.index'));

    $response->assertOk();
});

it('prevents comercial from viewing others requests', function () {
    $request = PaintDevelopmentRequest::factory()->create([
        'created_by' => $this->otherComercial->id,
        'status' => PaintDevelopmentRequestStatus::Draft,
    ]);

    $response = $this->actingAs($this->comercialUser)
        ->get(route('paint-development-requests.show', $request));

    $response->assertForbidden();
});

it('allows admin to view any request', function () {
    $request = PaintDevelopmentRequest::factory()->create([
        'created_by' => $this->comercialUser->id,
    ]);

    $response = $this->actingAs($this->adminUser)
        ->get(route('paint-development-requests.show', $request));

    $response->assertOk();
});

it('allows comercial to update own draft', function () {
    $request = PaintDevelopmentRequest::factory()->create([
        'created_by' => $this->comercialUser->id,
        'status' => PaintDevelopmentRequestStatus::Draft,
    ]);

    $response = $this->actingAs($this->comercialUser)
        ->put(route('paint-development-requests.update', $request), paintDevPayload([
            'project_name' => 'Proyecto actualizado',
        ]));

    $response->assertRedirect();
    $this->assertDatabaseHas('paint_development_requests', [
        'id' => $request->id,
        'project_name' => 'Proyecto actualizado',
    ]);
});

it('prevents comercial from updating submitted request', function () {
    $request = PaintDevelopmentRequest::factory()->submitted()->create([
        'created_by' => $this->comercialUser->id,
    ]);

    $response = $this->actingAs($this->comercialUser)
        ->put(route('paint-development-requests.update', $request), paintDevPayload());

    $response->assertForbidden();
});

it('sends the request with «Guardar y enviar», when creating and when editing a draft', function (Closure $save) {
    $save($this->actingAs($this->comercialUser), paintDevPayload(['_draft' => false]))->assertSessionHasNoErrors();

    $request = PaintDevelopmentRequest::query()->sole();

    expect($request->status)->toBe(PaintDevelopmentRequestStatus::Submitted)
        ->and($request->project_name)->toBe('Proyecto de prueba')
        ->and(Alert::query()->where('type', AlertType::PaintDevelopmentRequest)->where('is_resolved', false)->count())->toBe(1);
})->with([
    'al crear' => [fn ($test, array $payload) => $test->post(route('paint-development-requests.store'), $payload)],
    'al editar un borrador' => [fn ($test, array $payload) => $test->put(
        route('paint-development-requests.update', PaintDevelopmentRequest::factory()->create(['created_by' => $test->comercialUser->id])),
        $payload,
    )],
]);

it('allows admin to update status with valid transition: records who reviewed it and closes its alert', function () {
    $request = PaintDevelopmentRequest::factory()->create(['created_by' => $this->comercialUser->id]);
    $this->actingAs($this->comercialUser)->patch(route('paint-development-requests.submit', $request));
    $alert = Alert::query()->where('type', AlertType::PaintDevelopmentRequest)->sole();
    expect($alert->is_resolved)->toBeFalse();

    $response = $this->actingAs($this->adminUser)
        ->patch(route('paint-development-requests.update-status', $request), [
            'status' => PaintDevelopmentRequestStatus::InReview->value,
            'review_notes' => 'En revisión técnica',
        ]);

    $response->assertRedirect();
    $this->assertDatabaseHas('paint_development_requests', [
        'id' => $request->id,
        'status' => PaintDevelopmentRequestStatus::InReview->value,
        'review_notes' => 'En revisión técnica',
        'reviewed_by' => $this->adminUser->id,
    ]);
    expect($request->fresh()->reviewed_at)->not->toBeNull()
        ->and($alert->fresh()->is_resolved)->toBeTrue()
        ->and($alert->fresh()->resolved_by)->toBe($this->adminUser->id);
});

it('blocks invalid status transition', function () {
    $request = PaintDevelopmentRequest::factory()->approved()->create([
        'created_by' => $this->comercialUser->id,
    ]);

    $response = $this->actingAs($this->adminUser)
        ->patch(route('paint-development-requests.update-status', $request), [
            'status' => PaintDevelopmentRequestStatus::Draft->value,
        ]);

    $response->assertSessionHasErrors('status');
});

it('allows comercial to submit draft', function () {
    $request = PaintDevelopmentRequest::factory()->create([
        'created_by' => $this->comercialUser->id,
        'status' => PaintDevelopmentRequestStatus::Draft,
    ]);

    $response = $this->actingAs($this->comercialUser)
        ->patch(route('paint-development-requests.submit', $request));

    $response->assertRedirect();
    $this->assertDatabaseHas('paint_development_requests', [
        'id' => $request->id,
        'status' => PaintDevelopmentRequestStatus::Submitted->value,
    ]);
});

it('creates an alert when a request is submitted', function () {
    $request = PaintDevelopmentRequest::factory()->create([
        'created_by' => $this->comercialUser->id,
        'status' => PaintDevelopmentRequestStatus::Draft,
    ]);

    $this->actingAs($this->comercialUser)
        ->patch(route('paint-development-requests.submit', $request));

    $this->assertDatabaseHas('alerts', [
        'type' => AlertType::PaintDevelopmentRequest->value,
        'is_resolved' => false,
    ]);
});

// Las dos formas de enviar un borrador (el botón y «Cambiar estado») hacen lo mismo: antes, la segunda no avisaba a I+D.
it('sends a draft from the status change like the submit button: creates the alert', function () {
    $request = PaintDevelopmentRequest::factory()->create(['created_by' => $this->comercialUser->id]);

    $this->actingAs($this->adminUser)
        ->patch(route('paint-development-requests.update-status', $request), ['status' => PaintDevelopmentRequestStatus::Submitted->value])
        ->assertSessionHasNoErrors();

    expect($request->fresh()->status)->toBe(PaintDevelopmentRequestStatus::Submitted)
        ->and(Alert::query()->where('type', AlertType::PaintDevelopmentRequest)->where('is_resolved', false)->count())->toBe(1);
});

it('does not send a draft from the status change when its sample date already passed', function () {
    $request = PaintDevelopmentRequest::factory()->create([
        'created_by' => $this->comercialUser->id,
        'sample_due_date' => now()->subDays(3)->toDateString(),
    ]);

    // En `status`: es el campo que muestra la ventana de «Cambiar estado».
    $this->actingAs($this->adminUser)
        ->patch(route('paint-development-requests.update-status', $request), ['status' => PaintDevelopmentRequestStatus::Submitted->value])
        ->assertSessionHasErrors(['status' => 'La fecha de entrega de muestra ya pasó; actualízala antes de enviar.']);

    expect($request->fresh()->status)->toBe(PaintDevelopmentRequestStatus::Draft)
        ->and(Alert::query()->where('type', AlertType::PaintDevelopmentRequest)->exists())->toBeFalse();
});

it('neither offers nor accepts sending a draft from the status change without the submit permission', function () {
    $reviewer = userWithPermissions([Permission::PaintDevelopmentRequestsViewAll, Permission::PaintDevelopmentRequestsUpdateStatus]);
    $request = PaintDevelopmentRequest::factory()->create();
    $change = fn (PaintDevelopmentRequestStatus $status) => $this->actingAs($reviewer)
        ->patch(route('paint-development-requests.update-status', $request), ['status' => $status->value]);

    $this->actingAs($reviewer)
        ->get(route('paint-development-requests.show', $request))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('nextStatusOptions', 1)
            ->where('nextStatusOptions.0.value', PaintDevelopmentRequestStatus::Rejected->value));

    $change(PaintDevelopmentRequestStatus::Submitted)->assertForbidden();
    expect($request->fresh()->status)->toBe(PaintDevelopmentRequestStatus::Draft);

    // Rechazar sí es de quien revisa.
    $change(PaintDevelopmentRequestStatus::Rejected)->assertSessionHasNoErrors();
    expect($request->fresh()->status)->toBe(PaintDevelopmentRequestStatus::Rejected);
});

// La segunda persona abrió el borrador antes de que la primera guardara: queda entero lo de la segunda, no una mezcla.
it('keeps the whole second edit when two people edit the same draft', function () {
    $request = PaintDevelopmentRequest::factory()->create(['city' => 'Bogotá', 'project_name' => 'Original']);
    $second = $request->fresh();
    $service = app(PaintDevelopmentRequestService::class);

    $service->update($request->fresh(), paintDevPayload(['city' => 'Cali', 'project_name' => 'De la primera']));
    $service->update($second, paintDevPayload(['city' => 'Bogotá', 'project_name' => 'De la segunda']));

    expect($request->fresh())
        ->city->toBe('Bogotá')
        ->project_name->toBe('De la segunda');
});

it('allows admin to export pdf', function () {
    $request = PaintDevelopmentRequest::factory()->create([
        'created_by' => $this->comercialUser->id,
    ]);

    $response = $this->actingAs($this->adminUser)
        ->get(route('paint-development-requests.export-pdf', $request));

    $response->assertOk();
    $response->assertHeader('content-type', 'application/pdf');
    expect($response->headers->get('content-disposition'))
        ->toStartWith('inline;')
        ->toContain("SDR-{$request->request_number}.pdf");
});

it('requires client_name on store', function () {
    $payload = paintDevPayload();
    unset($payload['client_name']);

    $response = $this->actingAs($this->comercialUser)
        ->post(route('paint-development-requests.store'), $payload);

    $response->assertSessionHasErrors(['client_name']);
});

it('validates conditional fields on store', function () {
    $payload = paintDevPayload([
        'context_payload' => array_merge(
            paintDevPayload()['context_payload'],
            ['sustrato' => 'other', 'otro_sustrato' => '']
        ),
    ]);

    $response = $this->actingAs($this->comercialUser)
        ->post(route('paint-development-requests.store'), $payload);

    $response->assertSessionHasErrors('context_payload.otro_sustrato');
});

it('accepts only the codes of each option list', function (string $field, mixed $value) {
    $payload = paintDevPayload();
    data_set($payload, $field, $value);

    $this->actingAs($this->comercialUser)
        ->post(route('paint-development-requests.store'), $payload)
        ->assertSessionHasErrors($field);
})->with([
    'la etiqueta en vez del código' => ['context_payload.sustrato', 'Acero al carbono'],
    'un código de otra lista' => ['performance_payload.brillo', 'smooth'],
    'un valor inventado en una casilla' => ['context_payload.preparacion.0', '<script>x</script>'],
    '«Sí» en vez de yes' => ['context_payload.pintura_existente', 'Sí'],
]);

it('stores the four sections with their codes and shows their labels in the detail', function () {
    $this->actingAs($this->comercialUser)
        ->post(route('paint-development-requests.store'), paintDevPayload())
        ->assertRedirect();

    $request = PaintDevelopmentRequest::query()->sole();

    // `toEqual`: PostgreSQL no conserva el orden de las claves de un JSON.
    foreach (['context_payload', 'performance_payload', 'application_payload', 'specifications_payload'] as $section) {
        expect($request->{$section})->toEqual(paintDevPayload()[$section]);
    }

    $this->actingAs($this->comercialUser)
        ->get(route('paint-development-requests.show', $request))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('options.context_payload.sustrato.0', ['value' => 'carbon_steel', 'label' => 'Acero al carbono']));
});

it('validates temperature range on store', function () {
    $payload = paintDevPayload([
        'context_payload' => array_merge(
            paintDevPayload()['context_payload'],
            ['temp_min' => '50', 'temp_max' => '30']
        ),
    ]);

    $response = $this->actingAs($this->comercialUser)
        ->post(route('paint-development-requests.store'), $payload);

    $response->assertSessionHasErrors('context_payload.temp_max');
});

it('prevents produccion from accessing paint development requests', function () {
    $request = PaintDevelopmentRequest::factory()->create([
        'created_by' => $this->comercialUser->id,
        'status' => PaintDevelopmentRequestStatus::Submitted,
    ]);

    $this->actingAs($this->produccionUser)
        ->get(route('paint-development-requests.index'))
        ->assertForbidden();

    $this->actingAs($this->produccionUser)
        ->get(route('paint-development-requests.show', $request))
        ->assertForbidden();

    $this->actingAs($this->produccionUser)
        ->post(route('paint-development-requests.store'), paintDevPayload())
        ->assertForbidden();
});

// Auditoría 3.6, PR 5: PDR-02. Rangos físicos revisados contra productos reales (plan del PR 5, §4.2): aceptan
// cualquier recubrimiento que exista y rechazan el error de digitación que saldría tal cual en el PDF de I+D.
it('validates the physical range of the technical numbers', function (string $field, string $value, bool $valid) {
    $payload = paintDevPayload();
    data_set($payload, $field, $value);

    $response = $this->actingAs($this->comercialUser)
        ->post(route('paint-development-requests.store'), $payload);

    $valid ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors($field);
})->with([
    'servicio criogénico (−196 °C)' => ['context_payload.temp_min', '-196', true],
    'servicio bajo −200 °C' => ['context_payload.temp_min', '-201', false],
    'siliconado de alta temperatura (650 °C)' => ['context_payload.temp_max', '650', true],
    'servicio de mil millones de grados' => ['context_payload.temp_max', '1000000000', false],
    'temperatura con 3 decimales' => ['context_payload.temp_max', '25.125', false],
    'aplicación sobre superficie caliente (250 °C)' => ['application_payload.temp_aplicacion', '250', true],
    'aplicación a 300 °C' => ['application_payload.temp_aplicacion', '300', false],
    'humedad de 101 %' => ['application_payload.humedad_aplicacion', '101', false],
    'intumescente de 790 mils por mano' => ['application_payload.dft_max', '790', true],
    'espesor de 0' => ['application_payload.dft_min', '0', false],
    'adherencia de 3.000 psi' => ['performance_payload.adherencia_obj', '3000', true],
    'adherencia de 10.001 psi' => ['performance_payload.adherencia_obj', '10001', false],
    'cámara salina de 5.000 h' => ['performance_payload.camara_obj', '5000', true],
    'Delta E negativo' => ['performance_payload.delta_e', '-5', false],
    'Delta E de 0' => ['performance_payload.delta_e', '0', false],
    'Delta E de 1,5' => ['performance_payload.delta_e', '1.5', true],
    'sin VOC' => ['application_payload.voc', '0', true],
    'VOC de 1.001 g/L' => ['application_payload.voc', '1001', false],
    '21 manos' => ['application_payload.manos', '21', false],
    'pot life de 25 horas' => ['application_payload.pot_life', '1500', false],
]);

// Revisión del PR 5: un mínimo que no es un número ya tiene su error; antes valía 0 y agregaba un «mínima mayor que
// máxima» falso en el máximo.
it('reports a non numeric minimum only once', function (string $group, string $minField, string $maxField, string $max) {
    $payload = paintDevPayload();
    data_set($payload, "{$group}.{$minField}", 'abc');
    data_set($payload, "{$group}.{$maxField}", $max);

    $this->actingAs($this->comercialUser)
        ->post(route('paint-development-requests.store'), $payload)
        ->assertSessionHasErrors("{$group}.{$minField}")
        ->assertSessionDoesntHaveErrors("{$group}.{$maxField}");
})->with([
    'temperatura' => ['context_payload', 'temp_min', 'temp_max', '-5'],
    'espesor' => ['application_payload', 'dft_min', 'dft_max', '0.5'],
]);

it('does not send a request from create or edit without the submit permission', function () {
    // Un rol a la medida que crea y edita, pero no envía.
    $role = Role::create(['name' => 'Comercial sin enviar']);
    $role->givePermissionTo([
        Permission::PaintDevelopmentRequestsViewOwn->value,
        Permission::PaintDevelopmentRequestsCreate->value,
        Permission::PaintDevelopmentRequestsEdit->value,
    ]);
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->assignRole($role);

    $this->actingAs($user)->get(route('paint-development-requests.create'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('canSubmit', false));
    $this->actingAs($user)->post(route('paint-development-requests.store'), paintDevPayload(['_draft' => false]))
        ->assertForbidden();
    $this->actingAs($user)->post(route('paint-development-requests.store'), paintDevPayload())
        ->assertRedirect();

    $draft = PaintDevelopmentRequest::query()->sole();
    $this->actingAs($user)->put(route('paint-development-requests.update', $draft), paintDevPayload(['_draft' => false]))
        ->assertForbidden();

    expect($draft->fresh()->status)->toBe(PaintDevelopmentRequestStatus::Draft);
});
