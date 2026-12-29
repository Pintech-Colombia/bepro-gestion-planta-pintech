<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\Users\ChangeUserPasswordAction;
use App\Actions\Users\UpdateProfileAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Http\Requests\Settings\UpdatePasswordRequest;
use App\Models\User;
use App\Support\AuditUserAgent;
use App\Support\DeploymentEnvironment;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('Settings/Profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
            'passwordRequirements' => DeploymentEnvironment::passwordRequirements(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request, UpdateProfileAction $updateProfile): RedirectResponse
    {
        $updateProfile->execute(
            $request->user(),
            $request->safe()->except(['signature', 'remove_signature']),
            $request->file('signature'),
            $request->boolean('remove_signature'),
        );

        return to_route('profile.edit');
    }

    /**
     * Cambiar la propia contraseña, con la actual. La sesión que hace el cambio sigue abierta; las demás se cierran.
     */
    public function updatePassword(UpdatePasswordRequest $request, ChangeUserPasswordAction $changePassword): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $changePassword->execute($user, $request->validated('password'), $user, $request->ip(), AuditUserAgent::from($request));
        // Identificador nuevo: una copia de la cookie de esta sesión tampoco sigue dentro.
        $request->session()->regenerate(destroy: true);

        Inertia::flash('success', 'Contraseña cambiada. Se cerraron tus sesiones en otros equipos.');

        return to_route('profile.edit');
    }
}
