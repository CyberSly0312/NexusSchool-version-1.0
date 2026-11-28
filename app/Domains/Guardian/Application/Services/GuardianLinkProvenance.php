<?php

declare(strict_types=1);

namespace App\Domains\Guardian\Application\Services;

use App\Domains\Guardian\Infrastructure\Models\StudentGuardianRelationship;
use App\Domains\Guardian\Infrastructure\Models\StudentGuardianRelationshipHistory;
use App\Models\User;
use JsonException;
use RuntimeException;

/**
 * Verification-only attestation for the human-authorized `linked` history row.
 *
 * Signing is deliberately private to LinkGuardianAction and is performed after
 * all authorization and relationship checks have passed. This class only
 * verifies the structured, signed payload and revalidates the historical
 * actor, so it exposes no public capability to mint provenance.
 */
final class GuardianLinkProvenance
{
    private const VERSION = 1;

    private const EVENT = 'linked';

    /**
     * Verify the explicit payload produced by the authorized link action.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function isTrustedPayload(
        StudentGuardianRelationship $relationship,
        User $actor,
        array $payload,
    ): bool {
        if (! self::hasExpectedPayloadShape($payload)) {
            return false;
        }

        $expected = self::signature(
            (string) $relationship->school_id,
            (string) $relationship->getKey(),
            (string) $relationship->student_id,
            (string) $relationship->guardian_id,
            (string) $actor->getKey(),
        );

        if (! hash_equals($expected, $payload['provenance_signature'])) {
            return false;
        }

        return self::isActorCurrentlyAuthorized($actor, (string) $relationship->school_id);
    }

    public static function isTrustedHistory(StudentGuardianRelationshipHistory $history): bool
    {
        if ($history->event !== self::EVENT) {
            return false;
        }

        $rawPayload = $history->getRawOriginal('payload');

        if (! is_string($rawPayload)) {
            return false;
        }

        try {
            $payload = json_decode($rawPayload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        if (! is_array($payload) || ! self::hasExpectedPayloadShape($payload)) {
            return false;
        }

        if (! $history->school_id
            || ! $history->student_guardian_id
            || ! $history->student_id
            || ! $history->guardian_id
            || ! $history->user_id) {
            return false;
        }

        $expected = self::signature(
            (string) $history->school_id,
            (string) $history->student_guardian_id,
            (string) $history->student_id,
            (string) $history->guardian_id,
            (string) $history->user_id,
        );

        if (! hash_equals($expected, $payload['provenance_signature'])) {
            return false;
        }

        $actor = User::withTrashed()->whereKey($history->user_id)->first();

        return $actor instanceof User
            && self::isActorCurrentlyAuthorized($actor, (string) $history->school_id);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function hasExpectedPayloadShape(array $payload): bool
    {
        return count($payload) === 2
            && ($payload['provenance_version'] ?? null) === self::VERSION
            && is_string($payload['provenance_signature'] ?? null)
            && $payload['provenance_signature'] !== '';
    }

    private static function isActorCurrentlyAuthorized(User $actor, string $schoolId): bool
    {
        if ($actor->trashed()
            || ! $actor->isActive()
            || (string) $actor->school_id !== $schoolId) {
            return false;
        }

        return $actor->hasRole('super_admin')
            || $actor->getAllPermissions()->contains(
                fn ($permission): bool => $permission->name === 'guardian.link',
            );
    }

    private static function signature(
        string $schoolId,
        string $relationshipId,
        string $studentId,
        string $guardianId,
        string $actorId,
    ): string {
        return hash_hmac('sha256', self::canonical(
            $schoolId,
            $relationshipId,
            $studentId,
            $guardianId,
            $actorId,
        ), self::key());
    }

    /**
     * Structured JSON gives every bound identifier an unambiguous field and
     * boundary while keeping the payload deterministic for HMAC verification.
     *
     * @throws JsonException
     */
    private static function canonical(
        string $schoolId,
        string $relationshipId,
        string $studentId,
        string $guardianId,
        string $actorId,
    ): string {
        return json_encode([
            'format' => 'guardian-link-provenance',
            'version' => self::VERSION,
            'event' => self::EVENT,
            'school_id' => $schoolId,
            'relationship_id' => $relationshipId,
            'student_id' => $studentId,
            'guardian_id' => $guardianId,
            'actor_id' => $actorId,
        ], JSON_THROW_ON_ERROR);
    }

    private static function key(): string
    {
        $key = (string) config('app.key');

        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);

            if ($decoded === false || $decoded === '') {
                throw new RuntimeException('The application key is not a valid base64 key.');
            }

            return $decoded;
        }

        if ($key === '') {
            throw new RuntimeException('The application key is missing.');
        }

        return $key;
    }
}
