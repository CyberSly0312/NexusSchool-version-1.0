<?php
declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domains\User\DTOs\PasswordChangeCommand;
use App\Domains\User\Enums\PasswordChangeFailure;
use App\Domains\User\Exceptions\PasswordChangeException;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final class ForcedPasswordChangeController
{
    public function show(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return redirect()->route('school.gateway.login');
        }

        if (! $user->must_change_password) {
            return redirect()->route('school.gateway.select-panel');
        }

        return view('auth.forced-password-change', [
            'school' => tenant(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return redirect()->route('school.gateway.login');
        }

        if (! $user->must_change_password) {
            return redirect()->route('school.gateway.select-panel');
        }

        try {
            app(\App\Domains\User\Services\UserPasswordChangeService::class)->change(new PasswordChangeCommand(
                actor: $user,
                currentPassword: (string) $request->input('current_password', ''),
                newPassword: (string) $request->input('password', ''),
                newPasswordConfirmation: (string) $request->input('password_confirmation', ''),
                currentSessionId: $request->session()->getId(),
            ));
        } catch (PasswordChangeException $exception) {
            if ($exception->failure === PasswordChangeFailure::CurrentPassword) {
                throw ValidationException::withMessages([
                    'current_password' => [$exception->getMessage()],
                ]);
            }

            if ($exception->failure === PasswordChangeFailure::Validation) {
                throw ValidationException::withMessages([
                    'password' => $exception->validationMessages !== []
                        ? $exception->validationMessages
                        : [$exception->getMessage()],
                ]);
            }

            throw ValidationException::withMessages([
                'password' => [$exception->getMessage()],
            ]);
        }

        // Password changed and must_change_password cleared by the service.
        // Re-authenticate session context is preserved by revocation keeping current session.
        $request->session()->regenerate();

        return redirect()->route('school.gateway.select-panel');
    }
}
