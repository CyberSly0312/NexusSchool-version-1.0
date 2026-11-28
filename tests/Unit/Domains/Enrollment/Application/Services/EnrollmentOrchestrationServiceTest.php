<?php

declare(strict_types=1);

use App\Domains\Enrollment\Application\Contracts\EnrollmentAccountProvisioner;
use App\Domains\Enrollment\Application\DTOs\CreateEnrollmentData;
use App\Domains\Enrollment\Application\DTOs\EnrollmentOrchestrationCommand;
use App\Domains\Enrollment\Application\DTOs\GuardianAccountRequest;
use App\Domains\Enrollment\Application\DTOs\StudentAccountRequest;
use App\Domains\Enrollment\Application\Services\EnrollmentOrchestrationService;
use App\Domains\Enrollment\Domain\Enums\EnrollmentOrchestrationOutcome;
use App\Domains\Enrollment\Infrastructure\Models\Enrollment;
use App\Domains\Guardian\Domain\Enums\GuardianStatus;
use App\Domains\Guardian\Infrastructure\Models\Guardian;
use App\Domains\Guardian\Infrastructure\Models\StudentGuardianRelationship;
use App\Domains\Student\Infrastructure\Models\Student;
use App\Domains\System\Enums\AuditAction;
use App\Domains\System\Events\AuditRecorded;
use App\Domains\System\Listeners\AnalyticsCollector as SystemAnalyticsCollector;
use App\Domains\User\DTOs\EnrollmentProvisioningRequest;
use App\Domains\User\DTOs\EnrollmentProvisioningResult;
use App\Domains\User\DTOs\ParentPortalAccessRequest;
use App\Domains\User\DTOs\StudentEligibilityEvidence;
use App\Domains\User\Enums\EnrollmentProvisioningKind;
use App\Domains\User\Enums\EnrollmentProvisioningRejectionCode;
use App\Domains\User\Enums\UserStatus;
use App\Domains\User\Exceptions\EnrollmentProvisioningException;
use App\Domains\User\Services\EnrollmentLinkedAccountProvisioningService;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\UserInvitation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

afterEach(function (): void {
    if (tenancy()->initialized) {
        tenancy()->end();
    }

    Auth::logout();
    Mockery::close();
});

function task114Initialize(string $schoolId): void
{
    tenancy()->initialize($schoolId);
}

function task114Actor(
    string $schoolId,
    string $roleName = 'school_admin',
    UserStatus $status = UserStatus::Active,
    bool $createPermission = true,
): User {
    task114Initialize($schoolId);

    $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
    $permission = Permission::firstOrCreate(['name' => 'enrollment.create', 'guard_name' => 'web']);

    if ($createPermission) {
        $role->syncPermissions([$permission]);
    } else {
        $role->revokePermissionTo($permission);
    }

    /** @var User $actor */
    $actor = User::factory()->create([
        'school_id' => $schoolId,
        'status' => $status,
        'email' => 'task114-actor-'.Str::lower(Str::random(12)).'@example.test',
    ]);
    $actor->assignRole($role);
    Auth::login($actor);

    return $actor;
}

function task114Student(string $schoolId, string $suffix = '01'): Student
{
    return Student::factory()->create([
        'school_id' => $schoolId,
        'student_number' => 'STU-114-'.$suffix,
        'admission_number' => 'ADM-114-'.$suffix,
        'first_name' => 'Amina',
        'last_name' => 'Diallo',
        'email' => 'student-'.$suffix.'@example.test',
        'phone_number' => '+221 77 114 00 '.$suffix,
    ]);
}

function task114Guardian(string $schoolId, string $suffix = '01'): Guardian
{
    return Guardian::factory()->create([
        'school_id' => $schoolId,
        'guardian_number' => 'GUA-114-'.$suffix,
        'first_name' => 'Fatou'.$suffix,
        'last_name' => 'Sow',
        'email' => 'guardian-'.$suffix.'@example.test',
        'phone_number' => '+221 77 114 10 '.$suffix,
    ]);
}

function task114Relationship(string $schoolId, Student $student, Guardian $guardian): StudentGuardianRelationship
{
    return StudentGuardianRelationship::create([
        'school_id' => $schoolId,
        'student_id' => $student->getKey(),
        'guardian_id' => $guardian->getKey(),
        'name' => $guardian->getAttribute('first_name').' '.$guardian->getAttribute('last_name'),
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

/**
 * @return array{0: \App\Domains\Academic\Infrastructure\Models\AcademicCalendarYear, 1: \App\Domains\Academic\Infrastructure\Models\SchoolClass, 2: \App\Domains\Academic\Infrastructure\Models\AcademicProgram, 3: \App\Domains\Academic\Infrastructure\Models\EducationLevel}
 */
function task114AcademicContext(string $schoolId): array
{
    return makeEnrollmentContext($schoolId);
}

function task114Command(
    string $schoolId,
    Student $student,
    ?StudentAccountRequest $studentAccount = null,
    ?GuardianAccountRequest $guardianAccount = null,
): EnrollmentOrchestrationCommand {
    [$year, $class, $program, $level] = task114AcademicContext($schoolId);

    return new EnrollmentOrchestrationCommand(
        enrollment: new CreateEnrollmentData(
            schoolId: $schoolId,
            studentId: (int) $student->getKey(),
            academicCalendarYearId: (int) $year->getKey(),
            academicProgramId: (int) $program->getKey(),
            educationLevelId: (int) $level->getKey(),
            schoolClassId: (int) $class->getKey(),
            enrolledAt: '2026-11-28',
        ),
        studentAccount: $studentAccount,
        guardianAccount: $guardianAccount,
    );
}

function task114StudentRequest(Student $student): StudentAccountRequest
{
    return new StudentAccountRequest(
        eligibilityEvidence: new StudentEligibilityEvidence(true, true, 'DOSSIER-INTERNE-114'),
        email: (string) $student->getAttribute('email'),
        firstName: (string) $student->getAttribute('first_name'),
        lastName: (string) $student->getAttribute('last_name'),
        phone: $student->getAttribute('phone_number'),
    );
}

function task114GuardianRequest(Guardian $guardian): GuardianAccountRequest
{
    return new GuardianAccountRequest(
        portalAccess: new ParentPortalAccessRequest((int) $guardian->getKey(), true, true),
        email: (string) $guardian->getAttribute('email'),
        firstName: (string) $guardian->getAttribute('first_name'),
        lastName: (string) $guardian->getAttribute('last_name'),
        phone: $guardian->getAttribute('phone_number'),
    );
}

function task114Service(EnrollmentAccountProvisioner $provisioner): EnrollmentOrchestrationService
{
    return new EnrollmentOrchestrationService(
        app(\App\Domains\Enrollment\Application\Services\EnrollmentService::class),
        $provisioner,
        new \App\Domains\System\Services\AuditService(),
    );
}

function task114ProvisioningResult(
    EnrollmentProvisioningRequest $request,
    User $user,
    bool $created,
): EnrollmentProvisioningResult {
    return new EnrollmentProvisioningResult(
        user: $user,
        kind: $request->kind,
        userCreated: $created,
        enrollmentId: $request->enrollmentId,
        studentId: $request->kind === EnrollmentProvisioningKind::Student ? 'student-114' : null,
        guardianId: $request->kind === EnrollmentProvisioningKind::Parent ? 'guardian-114' : null,
        invitation: null,
        deliveryBlockReason: EnrollmentProvisioningRejectionCode::ActivationBlocked,
        matchReasonCodes: [],
    );
}

function task114AuditForOutcome(string $outcome): ?AuditLog
{
    return AuditLog::query()
        ->where('action', AuditAction::EnrollmentOrchestrationCompleted->value)
        ->whereJsonContains('new_values->outcome', $outcome)
        ->first();
}

test('enrollment without an account request does not invoke the provisioning port', function (): void {
    $schoolId = makeTenant();
    task114Actor($schoolId);
    $student = task114Student($schoolId);
    $provisioner = Mockery::mock(EnrollmentAccountProvisioner::class);
    $provisioner->shouldNotReceive('provision');

    $result = task114Service($provisioner)->execute(task114Command($schoolId, $student));

    expect($result->succeeded())->toBeTrue()
        ->and($result->outcome)->toBe(EnrollmentOrchestrationOutcome::NoAccountRequested)
        ->and($result->accountRequested)->toBeFalse()
        ->and($result->enrollment)->not->toBeNull()
        ->and(Enrollment::query()->count())->toBe(1)
        ->and(UserInvitation::query()->count())->toBe(0)
        ->and(task114AuditForOutcome('NO_ACCOUNT_REQUESTED'))->not->toBeNull();
});

test('an explicit student account request is passed through the port and mapped to created', function (): void {
    $schoolId = makeTenant();
    $actor = task114Actor($schoolId);
    $student = task114Student($schoolId);
    $newUser = User::factory()->create(['school_id' => $schoolId, 'email' => 'new-student-114@example.test']);

    $captured = null;
    $provisioner = Mockery::mock(EnrollmentAccountProvisioner::class);
    $provisioner->shouldReceive('provision')
        ->once()
        ->andReturnUsing(function (EnrollmentProvisioningRequest $request) use (&$captured, $newUser): EnrollmentProvisioningResult {
            $captured = $request;

            return task114ProvisioningResult($request, $newUser, true);
        });

    $result = task114Service($provisioner)->execute(
        task114Command($schoolId, $student, task114StudentRequest($student)),
    );

    expect($result->succeeded())->toBeTrue()
        ->and($result->outcome)->toBe(EnrollmentOrchestrationOutcome::AccountCreated)
        ->and($result->accountRequested)->toBeTrue()
        ->and($captured)->not->toBeNull()
        ->and($captured->kind)->toBe(EnrollmentProvisioningKind::Student)
        ->and($captured->schoolId)->toBe($schoolId)
        ->and($captured->actor->getKey())->toBe($actor->getKey())
        ->and($captured->explicitSchoolRequest)->toBeTrue()
        ->and($captured->studentEvidence?->isComplete())->toBeTrue()
        ->and(Enrollment::query()->count())->toBe(1);
});

test('a guardian portal request reuses an account through the port without creating a relationship', function (): void {
    $schoolId = makeTenant();
    task114Actor($schoolId);
    $student = task114Student($schoolId);
    $guardian = task114Guardian($schoolId);
    task114Relationship($schoolId, $student, $guardian);
    $existingUser = User::factory()->create(['school_id' => $schoolId, 'email' => 'existing-parent-114@example.test']);

    $captured = null;
    $provisioner = Mockery::mock(EnrollmentAccountProvisioner::class);
    $provisioner->shouldReceive('provision')
        ->once()
        ->andReturnUsing(function (EnrollmentProvisioningRequest $request) use (&$captured, $existingUser): EnrollmentProvisioningResult {
            $captured = $request;

            return task114ProvisioningResult($request, $existingUser, false);
        });

    $result = task114Service($provisioner)->execute(
        task114Command($schoolId, $student, null, task114GuardianRequest($guardian)),
    );

    expect($result->outcome)->toBe(EnrollmentOrchestrationOutcome::AccountReused)
        ->and($captured->kind)->toBe(EnrollmentProvisioningKind::Parent)
        ->and($captured->explicitSchoolRequest)->toBeTrue()
        ->and((string) $captured->parentRequest?->guardianId)->toBe((string) $guardian->getKey())
        ->and($captured->parentRequest?->isComplete())->toBeTrue()
        ->and(StudentGuardianRelationship::query()->count())->toBe(1);
});

test('an identity block rolls back the enrollment and any simulated partial user write', function (): void {
    $schoolId = makeTenant();
    task114Actor($schoolId);
    $student = task114Student($schoolId);

    $provisioner = Mockery::mock(EnrollmentAccountProvisioner::class);
    $provisioner->shouldReceive('provision')
        ->once()
        ->andReturnUsing(function (EnrollmentProvisioningRequest $request): never {
            User::factory()->create([
                'school_id' => $request->schoolId,
                'email' => 'partial-'.Str::lower(Str::random(10)).'@example.test',
            ]);

            throw EnrollmentProvisioningException::for(
                EnrollmentProvisioningRejectionCode::IdentityPossible,
                'Identité non prouvée.',
            );
        });

    $result = task114Service($provisioner)->execute(
        task114Command($schoolId, $student, task114StudentRequest($student)),
    );

    expect($result->succeeded())->toBeFalse()
        ->and($result->enrollment)->toBeNull()
        ->and($result->outcome)->toBe(EnrollmentOrchestrationOutcome::PossibleMatchRequiresReview)
        ->and($result->reasonCodes)->toContain('IDENTITY_POSSIBLE_MATCH')
        ->and(Enrollment::query()->count())->toBe(0)
        ->and(User::query()->where('email', 'like', 'partial-%')->count())->toBe(0)
        ->and(UserInvitation::query()->count())->toBe(0)
        ->and(task114AuditForOutcome('POSSIBLE_MATCH_REQUIRES_REVIEW'))->not->toBeNull()
        ->and(AuditLog::query()
            ->where('action', AuditAction::EnrollmentOrchestrationCompleted->value)
            ->whereJsonContains('new_values->outcome', 'ACCOUNT_CREATED')
            ->count())->toBe(0);
});

test('an identity conflict is audited distinctly and rolls back the enrollment', function (): void {
    $schoolId = makeTenant();
    task114Actor($schoolId);
    $student = task114Student($schoolId);

    $provisioner = Mockery::mock(EnrollmentAccountProvisioner::class);
    $provisioner->shouldReceive('provision')
        ->once()
        ->andThrow(EnrollmentProvisioningException::for(
            EnrollmentProvisioningRejectionCode::IdentityConflict,
            'Identité ambiguë.',
        ));

    $result = task114Service($provisioner)->execute(
        task114Command($schoolId, $student, task114StudentRequest($student)),
    );

    expect($result->outcome)->toBe(EnrollmentOrchestrationOutcome::IdentityConflict)
        ->and($result->reasonCodes)->toContain('IDENTITY_CONFLICT')
        ->and(Enrollment::query()->count())->toBe(0)
        ->and(task114AuditForOutcome('IDENTITY_CONFLICT'))->not->toBeNull();
});

test('a missing tenant context blocks before enrollment or provisioning', function (): void {
    $schoolId = makeTenant();
    $student = task114Student($schoolId);
    $provisioner = Mockery::mock(EnrollmentAccountProvisioner::class);
    $provisioner->shouldNotReceive('provision');

    $result = task114Service($provisioner)->execute(
        task114Command($schoolId, $student, task114StudentRequest($student)),
    );

    expect($result->succeeded())->toBeFalse()
        ->and($result->outcome)->toBe(EnrollmentOrchestrationOutcome::ProvisioningBlocked)
        ->and($result->reasonCodes)->toContain('TENANT_CONTEXT_MISSING')
        ->and(Enrollment::query()->count())->toBe(0)
        ->and(task114AuditForOutcome('PROVISIONING_BLOCKED'))->not->toBeNull();
});

test('a tenant mismatch blocks before enrollment or provisioning', function (): void {
    $tenantSchool = makeTenant('Tenant School');
    $requestedSchool = makeTenant('Requested School');
    task114Actor($tenantSchool);
    $student = task114Student($requestedSchool);
    $provisioner = Mockery::mock(EnrollmentAccountProvisioner::class);
    $provisioner->shouldNotReceive('provision');

    $result = task114Service($provisioner)->execute(
        task114Command($requestedSchool, $student, task114StudentRequest($student)),
    );

    expect($result->reasonCodes)->toContain('TENANT_CONTEXT_MISMATCH')
        ->and(Enrollment::query()->count())->toBe(0);
});

test('an inactive school blocks enrollment orchestration', function (): void {
    $schoolId = makeTenant('Suspended School', 'suspended');
    task114Actor($schoolId);
    $student = task114Student($schoolId);
    $provisioner = Mockery::mock(EnrollmentAccountProvisioner::class);
    $provisioner->shouldNotReceive('provision');

    $result = task114Service($provisioner)->execute(task114Command($schoolId, $student));

    expect($result->reasonCodes)->toContain('TENANT_SCHOOL_INACTIVE')
        ->and(Enrollment::query()->count())->toBe(0);
});

test('an unauthenticated actor blocks enrollment orchestration', function (): void {
    $schoolId = makeTenant();
    task114Initialize($schoolId);
    $student = task114Student($schoolId);
    $provisioner = Mockery::mock(EnrollmentAccountProvisioner::class);
    $provisioner->shouldNotReceive('provision');

    $result = task114Service($provisioner)->execute(task114Command($schoolId, $student));

    expect($result->reasonCodes)->toContain('ACTOR_NOT_AUTHENTICATED')
        ->and(Enrollment::query()->count())->toBe(0);
});

test('an inactive actor blocks enrollment orchestration', function (): void {
    $schoolId = makeTenant();
    task114Actor($schoolId, 'school_admin', UserStatus::Inactive);
    $student = task114Student($schoolId);
    $provisioner = Mockery::mock(EnrollmentAccountProvisioner::class);
    $provisioner->shouldNotReceive('provision');

    $result = task114Service($provisioner)->execute(task114Command($schoolId, $student));

    expect($result->reasonCodes)->toContain('ACTOR_INACTIVE')
        ->and(Enrollment::query()->count())->toBe(0);
});

test('a school admin without the enrollment create permission is blocked', function (): void {
    $schoolId = makeTenant();
    task114Actor($schoolId, 'teacher', UserStatus::Active, false);
    $student = task114Student($schoolId);
    $provisioner = Mockery::mock(EnrollmentAccountProvisioner::class);
    $provisioner->shouldNotReceive('provision');

    $result = task114Service($provisioner)->execute(task114Command($schoolId, $student));

    expect($result->reasonCodes)->toContain('ACTOR_NOT_AUTHORIZED')
        ->and(Enrollment::query()->count())->toBe(0);
});

test('a guardian from another school is blocked before enrollment', function (): void {
    $schoolId = makeTenant('Own School');
    $otherSchool = makeTenant('Other School');
    task114Actor($schoolId);
    $student = task114Student($schoolId);
    $guardian = task114Guardian($otherSchool, '99');
    $provisioner = Mockery::mock(EnrollmentAccountProvisioner::class);
    $provisioner->shouldNotReceive('provision');

    $result = task114Service($provisioner)->execute(
        task114Command($schoolId, $student, null, task114GuardianRequest($guardian)),
    );

    expect($result->reasonCodes)->toContain('GUARDIAN_SCHOOL_MISMATCH')
        ->and(Enrollment::query()->count())->toBe(0);
});

test('a student account request for a student from another school is blocked', function (): void {
    $schoolId = makeTenant('Own School');
    $otherSchool = makeTenant('Other School');
    task114Actor($schoolId);
    $student = task114Student($otherSchool, '99');
    $provisioner = Mockery::mock(EnrollmentAccountProvisioner::class);
    $provisioner->shouldNotReceive('provision');

    $result = task114Service($provisioner)->execute(
        task114Command($schoolId, $student, task114StudentRequest($student)),
    );

    expect($result->reasonCodes)->toContain('STUDENT_SCHOOL_MISMATCH')
        ->and(Enrollment::query()->count())->toBe(0);
});

test('an inactive guardian is rejected before enrollment or provisioning', function (): void {
    $schoolId = makeTenant();
    task114Actor($schoolId);
    $student = task114Student($schoolId);
    $guardian = task114Guardian($schoolId);
    $guardian->forceFill([
        'status' => GuardianStatus::Archived,
        'deleted_at' => null,
    ])->save();
    $provisioner = Mockery::mock(EnrollmentAccountProvisioner::class);
    $provisioner->shouldNotReceive('provision');

    $result = task114Service($provisioner)->execute(
        task114Command($schoolId, $student, null, task114GuardianRequest($guardian)),
    );

    expect($result->succeeded())->toBeFalse()
        ->and($result->reasonCodes)->toContain('GUARDIAN_INACTIVE')
        ->and(Enrollment::query()->count())->toBe(0)
        ->and($guardian->fresh()->user_id)->toBeNull();
});

test('a soft-deleted guardian is rejected before enrollment or provisioning', function (): void {
    $schoolId = makeTenant();
    task114Actor($schoolId);
    $student = task114Student($schoolId);
    $guardian = task114Guardian($schoolId);
    $guardian->delete();
    $provisioner = Mockery::mock(EnrollmentAccountProvisioner::class);
    $provisioner->shouldNotReceive('provision');

    $result = task114Service($provisioner)->execute(
        task114Command($schoolId, $student, null, task114GuardianRequest($guardian)),
    );

    expect($result->succeeded())->toBeFalse()
        ->and($result->reasonCodes)->toContain('GUARDIAN_SCHOOL_MISMATCH')
        ->and(Enrollment::query()->count())->toBe(0)
        ->and(Guardian::withTrashed()->whereKey($guardian->getKey())->firstOrFail()->user_id)->toBeNull();
});

test('a candidate mismatch is mapped to the identity conflict outcome and rolls back', function (): void {
    $schoolId = makeTenant();
    task114Actor($schoolId);
    $student = task114Student($schoolId);
    $provisioner = Mockery::mock(EnrollmentAccountProvisioner::class);
    $provisioner->shouldReceive('provision')
        ->once()
        ->andThrow(EnrollmentProvisioningException::for(
            EnrollmentProvisioningRejectionCode::IdentityCandidateMismatch,
            'Le candidat ne correspond pas à l’identité demandée.',
        ));

    $result = task114Service($provisioner)->execute(
        task114Command($schoolId, $student, task114StudentRequest($student)),
    );

    expect($result->outcome)->toBe(EnrollmentOrchestrationOutcome::IdentityConflict)
        ->and($result->reasonCodes)->toContain('IDENTITY_CANDIDATE_MISMATCH')
        ->and($result->enrollment)->toBeNull()
        ->and(Enrollment::query()->count())->toBe(0)
        ->and($student->fresh()->user_id)->toBeNull()
        ->and(task114AuditForOutcome('IDENTITY_CONFLICT'))->not->toBeNull();
});

test('an unexpected provisioning exception is audited after rollback and rethrown', function (): void {
    $schoolId = makeTenant();
    task114Actor($schoolId);
    $student = task114Student($schoolId);
    $provisioner = Mockery::mock(EnrollmentAccountProvisioner::class);
    $provisioner->shouldReceive('provision')
        ->once()
        ->andThrow(new RuntimeException('panne inattendue de test'));

    $thrown = null;

    try {
        task114Service($provisioner)->execute(
            task114Command($schoolId, $student, task114StudentRequest($student)),
        );
    } catch (RuntimeException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->not->toBeNull()
        ->and($thrown->getMessage())->toBe('panne inattendue de test')
        ->and(Enrollment::query()->count())->toBe(0)
        ->and($student->fresh()->user_id)->toBeNull()
        ->and(task114AuditForOutcome('PROVISIONING_BLOCKED'))->not->toBeNull()
        ->and((string) json_encode(task114AuditForOutcome('PROVISIONING_BLOCKED')?->new_values ?? []))
            ->toContain('ACCOUNT_PROVISIONING_FAILED');
});

test('a real student success followed by a real guardian failure rolls back every write and emits safe logs', function (): void {
    $schoolId = makeTenant();
    task114Actor($schoolId);
    Role::firstOrCreate(['name' => 'student', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'parent', 'guard_name' => 'web']);
    $student = task114Student($schoolId, 'rb');
    $guardian = task114Guardian($schoolId, 'rb');

    Event::listen(AuditRecorded::class, SystemAnalyticsCollector::class);
    $logs = [];
    Log::shouldReceive('info')->andReturnUsing(function (...$arguments) use (&$logs): void {
        $logs[] = $arguments;
    });

    $observed = new stdClass();
    $observed->studentResult = null;
    $provisioner = new class (new EnrollmentLinkedAccountProvisioningService(), $observed) implements EnrollmentAccountProvisioner {
        public function __construct(
            private readonly EnrollmentAccountProvisioner $inner,
            private readonly stdClass $observed,
        ) {
        }

        public function provision(EnrollmentProvisioningRequest $request): EnrollmentProvisioningResult
        {
            $result = $this->inner->provision($request);

            if ($request->kind === EnrollmentProvisioningKind::Student) {
                $this->observed->studentResult = $result;
            }

            return $result;
        }
    };

    $result = task114Service($provisioner)->execute(
        task114Command(
            $schoolId,
            $student,
            task114StudentRequest($student),
            task114GuardianRequest($guardian),
        ),
    );

    expect($result->succeeded())->toBeFalse()
        ->and($result->reasonCodes)->toContain('GUARDIAN_NOT_ENROLLMENT_LINKED')
        ->and($observed->studentResult)->not->toBeNull();

    /** @var EnrollmentProvisioningResult $studentResult */
    $studentResult = $observed->studentResult;
    $studentUserId = (string) $studentResult->user->getKey();

    expect(Enrollment::query()->count())->toBe(0)
        ->and(User::withTrashed()->whereKey($studentUserId)->exists())->toBeFalse()
        ->and(DB::table('model_has_roles')
            ->where('model_type', User::class)
            ->where('model_id', $studentUserId)
            ->exists())->toBeFalse()
        ->and(Student::withTrashed()->whereKey($student->getKey())->value('user_id'))->toBeNull()
        ->and(Guardian::withTrashed()->whereKey($guardian->getKey())->value('user_id'))->toBeNull()
        ->and(UserInvitation::query()->where('user_id', $studentUserId)->exists())->toBeFalse()
        ->and(AuditLog::query()
            ->where('action', AuditAction::Provisioned->value)
            ->where('auditable_id', $studentUserId)
            ->exists())->toBeFalse()
        ->and(task114AuditForOutcome('ACCOUNT_CREATED'))->toBeNull()
        ->and(task114AuditForOutcome('PROVISIONING_BLOCKED'))->not->toBeNull();

    $analytics = array_values(array_filter(
        $logs,
        static fn (array $call): bool => str_contains((string) ($call[0] ?? ''), 'System Analytics'),
    ));
    $serializedLogs = json_encode($analytics);

    expect($analytics)->not->toBeEmpty()
        ->and($serializedLogs)->not->toContain((string) $student->getAttribute('email'))
        ->and($serializedLogs)->not->toContain((string) $guardian->getAttribute('email'))
        ->and($serializedLogs)->not->toContain((string) $student->getAttribute('phone_number'))
        ->and($serializedLogs)->not->toContain((string) $guardian->getAttribute('phone_number'))
        ->and($serializedLogs)->not->toContain((string) $student->getAttribute('first_name'))
        ->and($serializedLogs)->not->toContain((string) $guardian->getAttribute('first_name'))
        ->and($serializedLogs)->not->toContain('token')
        ->and($serializedLogs)->not->toContain('password')
        ->and($serializedLogs)->not->toContain('mot_de_passe')
        ->and($serializedLogs)->not->toContain('http');
});

test('the concrete task 11.2 port provisions both explicit requests atomically', function (): void {
    $schoolId = makeTenant();
    $actor = task114Actor($schoolId);
    Role::firstOrCreate(['name' => 'student', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'parent', 'guard_name' => 'web']);
    $student = task114Student($schoolId);
    $guardian = task114Guardian($schoolId);
    task114Relationship($schoolId, $student, $guardian);

    $result = task114Service(new EnrollmentLinkedAccountProvisioningService())->execute(
        task114Command(
            $schoolId,
            $student,
            task114StudentRequest($student),
            task114GuardianRequest($guardian),
        ),
    );

    expect($result->succeeded())->toBeTrue()
        ->and($result->outcome)->toBe(EnrollmentOrchestrationOutcome::AccountCreated)
        ->and($result->provisioningResults)->toHaveCount(2)
        ->and(Enrollment::query()->count())->toBe(1)
        ->and(UserInvitation::query()->where('school_id', $schoolId)->count())->toBe(2)
        ->and(User::query()->where('school_id', $schoolId)->count())->toBe(3)
        ->and(User::query()->whereKey($actor->getKey())->exists())->toBeTrue()
        ->and($student->fresh()->user_id)->not->toBeNull()
        ->and($guardian->fresh()->user_id)->not->toBeNull()
        ->and(StudentGuardianRelationship::query()->count())->toBe(1)
        ->and(task114AuditForOutcome('ACCOUNT_CREATED'))->not->toBeNull();

    $auditJson = json_encode(task114AuditForOutcome('ACCOUNT_CREATED')?->new_values ?? []);
    $debug = var_export($result->__debugInfo(), true);

    expect($auditJson)->not->toContain((string) $student->getAttribute('email'))
        ->and($auditJson)->not->toContain((string) $guardian->getAttribute('phone_number'))
        ->and($debug)->not->toContain('token')
        ->and($debug)->not->toContain('mot_de_passe')
        ->and($debug)->not->toContain('password');
});

test('the provisioning port binds to the task 11.2 service', function (): void {
    expect(app(EnrollmentAccountProvisioner::class))->toBeInstanceOf(EnrollmentLinkedAccountProvisioningService::class);
});

test('the school admin role allowlist is unchanged by enrollment orchestration', function (): void {
    expect(\App\Domains\Role\Policies\SchoolAdminRolePolicy::ALLOWED_ROLES)
        ->toBe(['teacher', 'secretary', 'accountant']);
});
