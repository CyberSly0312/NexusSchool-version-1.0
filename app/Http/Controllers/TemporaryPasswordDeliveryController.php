<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\School\Models\School;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One-time display of a freshly generated temporary password.
 * The password is passed via server-side session flash (never URL, never DB).
 */
final class TemporaryPasswordDeliveryController
{
    public function __invoke(Request $request, string $school, string $user): View|Response
    {
        $actor = auth()->user();

        if (! $actor instanceof User
            || $actor->trashed()
            || ! $actor->isActive()
            || ! $actor->hasRole('super_admin')) {
            abort(403);
        }

        $payload = $request->session()->pull('temporary_password_payload');

        if (! is_array($payload)
            || ($payload['school_id'] ?? null) !== $school
            || (string) ($payload['user_id'] ?? null) !== (string) $user
            || ! is_string($payload['password'] ?? null)
            || $payload['password'] === '') {
            return response()->view('central.temporary-password-delivery-expired', [
                'schoolName' => (string) ($payload['school_name'] ?? ''),
            ], 404);
        }

        $schoolModel = School::query()->find($school);

        return view('central.temporary-password-delivery', [
            'school' => $schoolModel,
            'schoolName' => (string) ($payload['school_name'] ?? ($schoolModel?->name ?? '')),
            'targetEmail' => (string) ($payload['user_email'] ?? ''),
            'password' => (string) $payload['password'],
        ]);
    }
}
