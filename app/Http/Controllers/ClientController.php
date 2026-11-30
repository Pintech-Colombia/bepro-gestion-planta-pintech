<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Shared\DeleteUnusedRecordAction;
use App\Enums\Permission;
use App\Filters\ClientFilter;
use App\Http\Requests\Clients\IndexClientRequest;
use App\Http\Requests\Clients\StoreClientRequest;
use App\Http\Requests\Clients\UpdateClientRequest;
use App\Models\Client;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ClientController extends Controller
{
    public function __construct(private readonly DeleteUnusedRecordAction $deleteUnused) {}

    public function index(IndexClientRequest $request): Response
    {
        $user = $request->user();

        $clients = (new ClientFilter($request))
            ->apply(Client::query())
            ->orderBy('business_name')
            ->paginate(15)
            ->onEachSide(1)
            ->withQueryString();

        return Inertia::render('Clients/Index', [
            'clients' => $clients,
            'filters' => $request->validated(),
            'can' => [
                'create' => $user?->can(Permission::ClientsCreate->value) ?? false,
                'edit' => $user?->can(Permission::ClientsEdit->value) ?? false,
                'delete' => $user?->can(Permission::ClientsDelete->value) ?? false,
            ],
        ]);
    }

    public function create(): Response
    {
        $this->authorize('create', Client::class);

        return Inertia::render('Clients/Create');
    }

    public function store(StoreClientRequest $request): RedirectResponse
    {
        $this->authorize('create', Client::class);

        Client::create($request->validated());

        Inertia::flash('success', 'Cliente creado con éxito.');

        return redirect()->route('clients.index');
    }

    /**
     * Cliente nuevo sin salir de un formulario (la cotización): las mismas reglas, el mismo permiso y la misma auditoría
     * que `store`, pero responde con el cliente creado en JSON para que el formulario lo agregue a su lista y lo
     * seleccione. Responde solo los datos que usa el formulario.
     */
    public function quickStore(StoreClientRequest $request): JsonResponse
    {
        $this->authorize('create', Client::class);

        $client = Client::create($request->validated());

        return response()->json(
            $client->only(['id', 'business_name', 'nit', 'contact_name', 'phone', 'shipping_address']),
            201,
        );
    }

    public function edit(Request $request, Client $client): Response
    {
        $this->authorize('update', $client);

        return Inertia::render('Clients/Edit', [
            'client' => $client,
            'can' => [
                'deactivate' => $request->user()?->can('deactivate', $client) ?? false,
            ],
        ]);
    }

    public function update(UpdateClientRequest $request, Client $client): RedirectResponse
    {
        $this->authorize('update', $client);

        $validated = $request->validated();

        // Desactivar no se bloquea: sus cotizaciones y pedidos abiertos siguen su curso; solo deja de aparecer en los
        // documentos nuevos (docs/POLITICA_ELIMINACION.md §3.1).
        $activeChanged = array_key_exists('is_active', $validated)
            && (bool) $validated['is_active'] !== $client->is_active;

        if ($activeChanged && ! ($request->user()?->can('deactivate', $client) ?? false)) {
            abort(403, __('No tienes autorización para activar o desactivar clientes.'));
        }

        $client->update($validated);

        Inertia::flash('success', 'Cliente actualizado con éxito.');

        return redirect()->route('clients.index');
    }

    public function destroy(Client $client): RedirectResponse
    {
        $this->authorize('delete', $client);

        if (! $this->deleteUnused->execute($client)) {
            Inertia::flash('error', __('El cliente tiene cotizaciones o pedidos. Desactívalo en su lugar.'));

            return back();
        }

        Inertia::flash('success', 'Cliente eliminado con éxito.');

        return redirect()->route('clients.index');
    }
}
