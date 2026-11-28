<?php

declare(strict_types=1);

use App\Domains\Enrollment\Application\Services\EnrollmentIdentityAssociationService;
use App\Domains\Guardian\Domain\Enums\GuardianStatus;
use App\Domains\Guardian\Infrastructure\Models\Guardian;
use App\Domains\Guardian\Infrastructure\Models\StudentGuardianRelationship;
use App\Domains\Student\Infrastructure\Models\Student;
use App\Domains\User\Enums\EnrollmentProvisioningRejectionCode;
use App\Domains\User\Enums\UserStatus;
use App\Domains\User\Exceptions\EnrollmentProvisioningException;
use App\Models\User;

afterEach(function (): void {
    if (tenancy()->initialized) {
        tenancy()->end();
    }
});

function task114AssocUser(string $schoolId, string $suffix): User
{
    /** @var User $user */
    $user = User::factory()->create([
        'school_id' => $schoolId,
        'status' => UserStatus::Pending,
        'email' => 'assoc-user-'.$suffix.'@example.test',
    ]);

    return $user;
}

function task114AssocStudent(string $schoolId, string $suffix): Student
{
    return Student::factory()->create([
        'school_id' => $schoolId,
        'student_number' => 'STU-ASSOC-'.$suffix,
        'admission_number' => 'ADM-ASSOC-'.$suffix,
        'first_name' => 'Amina',
        'last_name' => 'Diallo',
        'email' => 'assoc-student-'.$suffix.'@example.test',
        'phone_number' => '+221 77 114 20 '.$suffix,
    ]);
}

function task114AssocGuardian(string $schoolId, string $suffix): Guardian
{
    return Guardian::factory()->create([
        'school_id' => $schoolId,
        'guardian_number' => 'GUA-ASSOC-'.$suffix,
        'first_name' => 'Fatou'.$suffix,
        'last_name' => 'Sow',
        'email' => 'assoc-guardian-'.$suffix.'@example.test',
        'phone_number' => '+221 77 114 30 '.$suffix,
    ]);
}

function task114AssocRelationship(string $schoolId, Student $student, Guardian $guardian): StudentGuardianRelationship
{
    return StudentGuardianRelationship::create([
        'school_id' => $schoolId,
        'student_id' => $student->getKey(),
        'guardian_id' => $guardian->getKey(),
        'name' => 'Fatou Sow',
        'phone' => $guardian->getAttribute('phone_number'),
        'email' => $guardian->getAttribute('email'),
        'relationship' => 'mother',
        'is_primary' => true,
        'is_emergency_contact' => true,
        'is_authorized_pickup' => true,
        'is_financial_responsible' => true,
        'is_notification_recipient' => true,
        'is_medical_contact' => false,
    ]);
}

function task114AssocRejectionCode(callable $callback): EnrollmentProvisioningRejectionCode
{
    try {
        $callback();
    } catch (EnrollmentProvisioningException $exception) {
        return $exception->reasonCode;
    }

    throw new RuntimeException('Expected an EnrollmentProvisioningException.');
}

test('a same-school student identity is associated without changing account status or relationships', function (): void {
    $schoolId = makeTenant();
    tenancy()->initialize($schoolId);
    $user = task114AssocUser($schoolId, 'student');
    $student = task114AssocStudent($schoolId, '01');
    $guardian = task114AssocGuardian($schoolId, '01');
    task114AssocRelationship($schoolId, $student, $guardian);
    $relationshipCount = StudentGuardianRelationship::query()->count();

    (new EnrollmentIdentityAssociationService())->associateStudentAccount($student, $user, $schoolId);

    expect($student->fresh()->user_id)->not->toBeNull()
        ->and((string) $student->fresh()->user_id)->toBe((string) $user->getKey())
        ->and($user->fresh()->status)->toBe(UserStatus::Pending)
        ->and($guardian->fresh()->user_id)->toBeNull()
        ->and(StudentGuardianRelationship::query()->count())->toBe($relationshipCount);
});

test('a same-school guardian identity is associated without authorizing child access or activating the account', function (): void {
    $schoolId = makeTenant();
    tenancy()->initialize($schoolId);
    $user = task114AssocUser($schoolId, 'guardian');
    $student = task114AssocStudent($schoolId, '02');
    $guardian = task114AssocGuardian($schoolId, '02');
    task114AssocRelationship($schoolId, $student, $guardian);
    $relationshipCount = StudentGuardianRelationship::query()->count();

    (new EnrollmentIdentityAssociationService())->associateGuardianAccount($guardian, $user, $schoolId);

    expect($guardian->fresh()->user_id)->not->toBeNull()
        ->and((string) $guardian->fresh()->user_id)->toBe((string) $user->getKey())
        ->and($student->fresh()->user_id)->toBeNull()
        ->and($user->fresh()->status)->toBe(UserStatus::Pending)
        ->and(StudentGuardianRelationship::query()->count())->toBe($relationshipCount)
        ->and(StudentGuardianRelationship::query()
            ->where('guardian_id', $guardian->getKey())
            ->where('portal_access_status', 'authorized')
            ->count())->toBe(0);
});

test('a conflicting student association is rejected without overwriting the existing association', function (): void {
    $schoolId = makeTenant();
    tenancy()->initialize($schoolId);
    $user = task114AssocUser($schoolId, 'conflict-student');
    $target = task114AssocStudent($schoolId, '03');
    $other = task114AssocStudent($schoolId, '04');
    $other->forceFill(['user_id' => $user->getKey()])->save();

    $code = task114AssocRejectionCode(
        fn () => (new EnrollmentIdentityAssociationService())->associateStudentAccount($target, $user, $schoolId),
    );

    expect($code)->toBe(EnrollmentProvisioningRejectionCode::IdentityConflict)
        ->and($target->fresh()->user_id)->toBeNull()
        ->and((string) $other->fresh()->user_id)->toBe((string) $user->getKey());
});

test('a conflicting guardian association is rejected without overwriting the existing association', function (): void {
    $schoolId = makeTenant();
    tenancy()->initialize($schoolId);
    $user = task114AssocUser($schoolId, 'conflict-guardian');
    $target = task114AssocGuardian($schoolId, '03');
    $other = task114AssocGuardian($schoolId, '04');
    $other->forceFill(['user_id' => $user->getKey()])->save();

    $code = task114AssocRejectionCode(
        fn () => (new EnrollmentIdentityAssociationService())->associateGuardianAccount($target, $user, $schoolId),
    );

    expect($code)->toBe(EnrollmentProvisioningRejectionCode::IdentityConflict)
        ->and($target->fresh()->user_id)->toBeNull()
        ->and((string) $other->fresh()->user_id)->toBe((string) $user->getKey());
});

test('one user cannot be associated with both a student and a guardian identity', function (): void {
    $schoolId = makeTenant();
    tenancy()->initialize($schoolId);
    $user = task114AssocUser($schoolId, 'cross-domain');
    $student = task114AssocStudent($schoolId, '05');
    $guardian = task114AssocGuardian($schoolId, '05');
    $guardian->forceFill(['user_id' => $user->getKey()])->save();

    $studentCode = task114AssocRejectionCode(
        fn () => (new EnrollmentIdentityAssociationService())->associateStudentAccount($student, $user, $schoolId),
    );

    $guardian->forceFill(['user_id' => null])->save();
    $student->forceFill(['user_id' => $user->getKey()])->save();

    $guardianCode = task114AssocRejectionCode(
        fn () => (new EnrollmentIdentityAssociationService())->associateGuardianAccount($guardian, $user, $schoolId),
    );

    expect($studentCode)->toBe(EnrollmentProvisioningRejectionCode::IdentityConflict)
        ->and($guardianCode)->toBe(EnrollmentProvisioningRejectionCode::IdentityConflict)
        ->and($guardian->fresh()->user_id)->toBeNull()
        ->and((string) $student->fresh()->user_id)->toBe((string) $user->getKey());
});

test('association rejects a cross-school student or user', function (bool $foreignStudent): void {
    $schoolId = makeTenant('Association Own School');
    $foreignSchoolId = makeTenant('Association Other School');
    tenancy()->initialize($schoolId);
    $user = task114AssocUser($foreignStudent ? $schoolId : $foreignSchoolId, 'cross-school');
    $student = task114AssocStudent($foreignStudent ? $foreignSchoolId : $schoolId, '06');

    $code = task114AssocRejectionCode(
        fn () => (new EnrollmentIdentityAssociationService())->associateStudentAccount($student, $user, $schoolId),
    );

    expect($code)->toBe(EnrollmentProvisioningRejectionCode::EnrollmentMismatch)
        ->and($student->fresh()->user_id)->toBeNull();
})->with([true, false]);

test('inactive, soft-deleted and cross-school guardians cannot be associated', function (string $state): void {
    $schoolId = makeTenant('Association Guardian School');
    $foreignSchoolId = makeTenant('Association Guardian Other School');
    tenancy()->initialize($schoolId);
    $user = task114AssocUser($schoolId, 'guardian-state');
    $guardian = task114AssocGuardian($state === 'cross-school' ? $foreignSchoolId : $schoolId, '07');

    if ($state === 'inactive') {
        $guardian->forceFill([
            'status' => GuardianStatus::Archived,
            'deleted_at' => null,
        ])->save();
    } elseif ($state === 'soft-deleted') {
        $guardian->delete();
    }

    $code = task114AssocRejectionCode(
        fn () => (new EnrollmentIdentityAssociationService())->associateGuardianAccount($guardian, $user, $schoolId),
    );

    $expected = $state === 'inactive'
        ? EnrollmentProvisioningRejectionCode::GuardianInactive
        : EnrollmentProvisioningRejectionCode::EnrollmentMismatch;

    /** @var Guardian $freshGuardian */
    $freshGuardian = Guardian::withTrashed()->whereKey($guardian->getKey())->firstOrFail();

    expect($code)->toBe($expected)
        ->and($freshGuardian->user_id)->toBeNull();
})->with(['inactive', 'soft-deleted', 'cross-school']);

test('reassociating the same identity is idempotent', function (): void {
    $schoolId = makeTenant();
    tenancy()->initialize($schoolId);
    $user = task114AssocUser($schoolId, 'idempotent');
    $student = task114AssocStudent($schoolId, '08');
    $student->forceFill(['user_id' => $user->getKey()])->save();

    (new EnrollmentIdentityAssociationService())->associateStudentAccount($student, $user, $schoolId);

    expect((string) $student->fresh()->user_id)->toBe((string) $user->getKey())
        ->and($user->fresh()->status)->toBe(UserStatus::Pending);
});
