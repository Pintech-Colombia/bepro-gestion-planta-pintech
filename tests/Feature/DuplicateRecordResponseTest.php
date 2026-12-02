<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

// Un dato repetido que la validación dejó pasar (dos envíos a la vez, o un doble clic): el choque con el índice único
// de la base vuelve al formulario con un aviso, no con un error 500 (DuplicateRecordResponse).
beforeEach(function () {
    Schema::create('duplicate_probes', function (Blueprint $table) {
        $table->id();
        $table->string('name');
    });
    // Como los catálogos reales (bodegas, proveedores, categorías…): único sin distinguir mayúsculas.
    DB::statement('CREATE UNIQUE INDEX duplicate_probes_name_lower_unique ON duplicate_probes (LOWER(name))');
    DB::table('duplicate_probes')->insert(['name' => 'Bodega norte']);

    // Guarda lo que llega sin validar `unique`: es lo que pasa cuando otra petición guardó el mismo dato un instante antes.
    Route::middleware('web')->match(['post', 'put'], '/_duplicate-test', function () {
        DB::table('duplicate_probes')->insert(['name' => request('name')]);

        return back();
    });
});

$message = 'No se guardó: algún dato ya está registrado (otra persona lo acaba de guardar, o el formulario se envió dos veces). Revisa la lista y vuelve a intentarlo.';

it('vuelve al formulario con un aviso de que no se guardó', function () use ($message) {
    Exceptions::fake();

    $this->from('/formulario')
        ->withHeader('X-Inertia', 'true')
        ->post('/_duplicate-test', ['name' => 'BODEGA NORTE'])
        ->assertRedirect('/formulario')
        ->assertInertiaFlash('error', __($message));

    // Se sigue registrando en el log: si la causa es una validación que falta, no queda escondida.
    Exceptions::assertReported(UniqueConstraintViolationException::class);
});

it('responde 303 a una edición, como cualquier envío de Inertia que vuelve atrás', function () use ($message) {
    $this->from('/formulario')
        ->withHeader('X-Inertia', 'true')
        ->put('/_duplicate-test', ['name' => 'Bodega norte'])
        ->assertStatus(303)
        ->assertInertiaFlash('error', __($message));
});

it('deja el manejo de siempre fuera de los envíos de Inertia', function () {
    $this->postJson('/_duplicate-test', ['name' => 'Bodega norte'])->assertServerError();
});
