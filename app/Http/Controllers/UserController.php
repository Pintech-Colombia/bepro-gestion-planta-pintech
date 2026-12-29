<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Users\ChangeUserPasswordAction;
use App\Actions\Users\CreateUserAction;
use App\Actions\Users\DeleteUserAction;
use App\Actions\Users\UpdateUserAction;
use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Filters\UserFilter;
use App\Http\Requests\Admin\IndexUserRequest;
use App\Http\Requests\Users\StoreUserRequest;
use App\Http\Requests\Users\UpdateUserPasswordRequest;
use App\Http\Requests\Users\UpdateUserRequest;
use App\Models\User;
use App\Services\Roles\AssignableRoleService;
use App\Support\AuditUserAgent;
use App\Support\DeploymentEnvironment;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    public function __construct(
        private readonly AssignableRoleService $assignableRoleService,
        private readonly CreateUserAction $createUser,
        private readonly UpdateUserAction $updateUser,
        private readonly DeleteUserAction $deleteUser,
        private readonly ChangeUserPasswordAction $changeUserPassword,
    ) {}

    /**
     * Mostrar lista de usuarios.
     */
    public function index(IndexUserRequest $request): Response
    {
        $actor = $request->user();

        // roles.permissions y permissions: la policy compara los permisos de cada fila con los de quien consulta.
        $users = (new UserFilter($request))
            ->apply(User::with(['roles.permissions', 'permissions']))
            // `latest('id')` desempata: sin él la paginación puede repetir o saltarse registros.
            ->latest()
            ->latest('id')
            ->paginate(15)
            ->onEachSide(1)
            ->withQueryString()
            ->through(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role_label' => SystemRole::labelFor($user->roles->first()?->name),
                'is_active' => (bool) $user->is_active,
                'last_login_at' => $user->last_login_at,
                'created_at' => $user->created_at,
                // Por fila, como en roles: sin esto la tabla ofrece acciones que la policy rechaza con 403. La propia
                // cuenta no se elimina (destroy).
                'can' => [
                    'update' => $actor?->can('update', $user) ?? false,
                    'delete' => ($actor?->can('delete', $user) ?? false) && $user->id !== $actor?->id,
                ],
            ]);

        // La actividad reciente es auditoría: solo con audit_logs.view (docs/MATRIZ_RBAC.md).
        $canViewActivity = $actor?->can(Permission::AuditLogsView->value) ?? false;
        $activities = $canViewActivity
            ? Activity::with('causer')->latest()->latest('id')->take(5)->get()
            : collect();

        return Inertia::render('Admin/Users/Index', [
            'users' => $users,
            'filters' => $request->validated(),
            'recentActivities' => $activities,
            'can' => [
                'create' => $actor?->can('create', User::class) ?? false,
                'viewActivity' => $canViewActivity,
            ],
        ]);
    }

    /**
     * Mostrar formulario para crear usuario.
     */
    public function create(): Response
    {
        return Inertia::render('Admin/Users/Create', [
            'roles' => $this->assignableRoles(),
            'passwordRequirements' => DeploymentEnvironment::passwordRequirements(),
        ]);
    }

    /**
     * Guardar nuevo usuario en la base de datos.
     */
    public function store(StoreUserRequest $request): RedirectResponse
    {
        $this->createUser->execute($request->validated(), $request->file('signature'));

        Inertia::flash('success', 'Usuario creado exitosamente.');

        return redirect()->route('users.index');
    }

    /**
     * Mostrar formulario para editar usuario.
     */
    public function edit(User $user): Response
    {
        $this->authorize('update', $user);

        $user->load('roles');

        return Inertia::render('Admin/Users/Edit', [
            'user' => $user,
            'roles' => $this->assignableRoles(),
            'passwordRequirements' => DeploymentEnvironment::passwordRequirements(),
            'can' => [
                'changePassword' => Gate::allows('changePassword', $user),
            ],
        ]);
    }

    /**
     * Poner una contraseña nueva a otro usuario.
     */
    public function updatePassword(UpdateUserPasswordRequest $request, User $user): RedirectResponse
    {
        $this->changeUserPassword->execute($user, $request->validated('password'), $request->user(), $request->ip(), AuditUserAgent::from($request));

        Inertia::flash('success', 'Contraseña cambiada. Sus sesiones abiertas se cerraron.');

        return redirect()->route('users.edit', $user);
    }

    /**
     * Actualizar usuario.
     */
    public function update(UpdateUserRequest $request, User $user): RedirectResponse
    {
        $validated = $request->validated();

        $currentRole = $user->roles->first()?->name;
        $roleChanged = $validated['role'] !== $currentRole;

        if ($roleChanged && ! ($request->user()?->can('manageRoles', User::class) ?? false)) {
            abort(403, 'No tienes autorización para cambiar el rol de los usuarios.');
        }

        try {
            $this->updateUser->execute($user, $validated, $request->user(), $request->file('signature'), $request->boolean('remove_signature'));
        } catch (DomainException $e) {
            Inertia::flash('error', $e->getMessage());

            return back();
        }

        Inertia::flash('success', 'Usuario actualizado exitosamente.');

        return redirect()->route('users.index');
    }

    /**
     * Eliminar usuario.
     *
     * Bloquea la eliminación si el usuario:
     * - Es el mismo que está autenticado (auto-eliminación).
     * - Tiene registros en tablas con FK created_by (órdenes, fórmulas, movimientos, etc.).
     * - Tiene actividad registrada vía Spatie activity log.
     */
    public function destroy(Request $request, User $user): RedirectResponse
    {
        $this->authorize('delete', $user);

        try {
            $deleted = $this->deleteUser->execute($user, $request->user());
        } catch (DomainException $e) {
            Inertia::flash('error', $e->getMessage());

            return back();
        }

        if (! $deleted) {
            Inertia::flash('error', 'No se puede eliminar el usuario porque tiene registros asociados en el sistema. Desactiva su cuenta en su lugar.');

            return back();
        }

        Inertia::flash('success', 'Usuario eliminado exitosamente.');

        return redirect()->route('users.index');
    }

    /**
     * Roles que el usuario autenticado puede asignar, sin escalada de privilegios (AssignableRoleService).
     *
     * @return array<int, array{id: int, name: string, label: string}>
     */
    private function assignableRoles(): array
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            return [];
        }

        return $this->assignableRoleService->for($actor)
            ->map(fn (Role $role): array => $this->roleOption($role))
            ->values()
            ->all();
    }

    /**
     * @return array{id: int, name: string, label: string}
     */
    private function roleOption(Role $role): array
    {
        return [
            'id' => $role->id,
            'name' => $role->name,
            'label' => SystemRole::labelFor($role->name),
        ];
    }
}
