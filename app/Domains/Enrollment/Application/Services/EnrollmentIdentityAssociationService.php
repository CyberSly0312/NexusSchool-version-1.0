<?php

declare(strict_types=1);

namespace App\Domains\Enrollment\Application\Services;

use App\Domains\Guardian\Infrastructure\Models\Guardian;
use App\Domains\Student\Infrastructure\Models\Student;
use App\Domains\User\Enums\EnrollmentProvisioningRejectionCode;
use App\Domains\User\Exceptions\EnrollmentProvisioningException;
use App\Models\User;

/**
 * Persists the narrow identity association created by enrollment orchestration.
 *
 * This service only writes `students.user_id` or `guardians.user_id`. It never
 * creates, updates or authorizes a Guardian–Student relationship, never grants
 * portal access and never activates an account. Task 11.3 remains the sole
 * authority for child-level relationship authorization.
 */
final class EnrollmentIdentityAssociationService
{
    public function associateStudentAccount(Student $student, User $user, string $schoolId): void
    {
        $this->assertOwnership($student, $user, $schoolId);
        $this->assertNoStudentAssociation($user, $student);
        $this->assertNoGuardianAssociation($user);

        $this->persist($student, $user);
    }

    public function associateGuardianAccount(Guardian $guardian, User $user, string $schoolId): void
    {
        $this->assertOwnership($guardian, $user, $schoolId);

        if (! $guardian->isActive()) {
            throw EnrollmentProvisioningException::for(
                EnrollmentProvisioningRejectionCode::GuardianInactive,
                'Le tuteur sélectionné n’est pas actif.',
            );
        }

        $this->assertNoStudentAssociation($user);
        $this->assertNoGuardianAssociation($user, $guardian);

        $this->persist($guardian, $user);
    }

    private function assertOwnership(Student|Guardian $entity, User $user, string $schoolId): void
    {
        if ((string) $entity->getAttribute('school_id') !== $schoolId
            || $entity->trashed()
            || (string) $user->getAttribute('school_id') !== $schoolId
            || $user->trashed()) {
            throw EnrollmentProvisioningException::for(
                EnrollmentProvisioningRejectionCode::EnrollmentMismatch,
                'L’association d’identité doit rester dans le même établissement.',
            );
        }
    }

    private function assertNoStudentAssociation(User $user, ?Student $excluded = null): void
    {
        $query = Student::withTrashed()
            ->where('user_id', $user->getKey());

        if ($excluded !== null) {
            $query->whereKeyNot($excluded->getKey());
        }

        if ($query->exists()) {
            $this->conflict();
        }
    }

    private function assertNoGuardianAssociation(User $user, ?Guardian $excluded = null): void
    {
        $query = Guardian::withTrashed()
            ->where('user_id', $user->getKey());

        if ($excluded !== null) {
            $query->whereKeyNot($excluded->getKey());
        }

        if ($query->exists()) {
            $this->conflict();
        }
    }

    private function persist(Student|Guardian $entity, User $user): void
    {
        $current = $entity->getAttribute('user_id');

        if ($current !== null && (string) $current === (string) $user->getKey()) {
            return;
        }

        $entity->forceFill(['user_id' => $user->getKey()])->save();
    }

    private function conflict(): never
    {
        throw EnrollmentProvisioningException::for(
            EnrollmentProvisioningRejectionCode::IdentityConflict,
            'Ce compte est déjà associé à une autre identité.',
        );
    }
}
