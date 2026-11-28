<?php

declare(strict_types=1);

namespace App\Domains\Enrollment\Application\Services;

use App\Domains\Enrollment\Application\Contracts\EnrollmentAccountProvisioner;
use App\Domains\Enrollment\Application\DTOs\EnrollmentOrchestrationCommand;
use App\Domains\Enrollment\Application\DTOs\EnrollmentOrchestrationResult;
use App\Domains\Enrollment\Domain\Enums\EnrollmentOrchestrationOutcome;
use App\Domains\Enrollment\Domain\Enums\EnrollmentOrchestrationRejectionCode;
use App\Domains\Enrollment\Infrastructure\Models\Enrollment;
use App\Domains\Guardian\Infrastructure\Models\Guardian;
use App\Domains\School\Models\School;
use App\Domains\Student\Infrastructure\Models\Student;
use App\Domains\System\Enums\AuditAction;
use App\Domains\System\Services\AuditService;
use App\Domains\User\DTOs\EnrollmentProvisioningRequest;
use App\Domains\User\DTOs\EnrollmentProvisioningResult;
use App\Domains\User\Enums\EnrollmentProvisioningRejectionCode;
use App\Domains\User\Exceptions\EnrollmentProvisioningException;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Canonical enrollment orchestration for Task 11.4.
 *
 * This is the only place where enrollment creation and explicit account
 * requests are combined. Tenant, actor and ownership are always resolved by
 * the application layer; presentation layers pass only canonical enrollment
 * data plus explicit opt-in requests. The outer transaction spans enrollment
 * creation and all requested account writes, so any required provisioning
 * failure rolls the whole workflow back.
 */
final class EnrollmentOrchestrationService
{
    public function __construct(
        private readonly EnrollmentService $enrollments,
        private readonly EnrollmentAccountProvisioner $provisioner,
        private readonly AuditService $audit,
        private readonly EnrollmentIdentityAssociationService $associations = new EnrollmentIdentityAssociationService(),
    ) {
    }

    public function execute(EnrollmentOrchestrationCommand $command): EnrollmentOrchestrationResult
    {
        $accountRequested = $command->hasAccountRequest();
        $authenticatedActor = Auth::user();
        $actor = $authenticatedActor instanceof User ? $authenticatedActor : null;
        $tenant = tenant();

        if (! $tenant instanceof School) {
            return $this->reject(
                EnrollmentOrchestrationRejectionCode::TenantContextMissing,
                $command,
                $actor,
                null,
            );
        }

        $tenantId = (string) $tenant->getKey();
        $requestedSchoolId = trim($command->enrollment->schoolId);

        if ($tenantId === '' || $requestedSchoolId === '' || $tenantId !== $requestedSchoolId) {
            return $this->reject(
                EnrollmentOrchestrationRejectionCode::TenantContextMismatch,
                $command,
                $actor,
                $tenant,
            );
        }

        if ($tenant->trashed() || ! $tenant->isActive()) {
            return $this->reject(
                EnrollmentOrchestrationRejectionCode::TenantSchoolInactive,
                $command,
                $actor,
                $tenant,
            );
        }

        if (! $actor instanceof User) {
            return $this->reject(
                EnrollmentOrchestrationRejectionCode::ActorNotAuthenticated,
                $command,
                null,
                $tenant,
            );
        }

        /** @var User|null $persistedActor */
        $persistedActor = User::query()->whereKey($actor->getKey())->first();

        if (! $persistedActor instanceof User || $persistedActor->trashed() || ! $persistedActor->isActive()) {
            return $this->reject(
                EnrollmentOrchestrationRejectionCode::ActorInactive,
                $command,
                $actor,
                $tenant,
            );
        }

        if (! $persistedActor->hasRole('school_admin')
            || (string) $persistedActor->school_id !== $tenantId
            || ! Gate::forUser($persistedActor)->allows('create', Enrollment::class)) {
            return $this->reject(
                EnrollmentOrchestrationRejectionCode::ActorNotAuthorized,
                $command,
                $persistedActor,
                $tenant,
            );
        }

        if ($command->studentAccount !== null
            && ! Student::query()
                ->forSchool($tenantId)
                ->whereKey($command->enrollment->studentId)
                ->exists()) {
            return $this->reject(
                EnrollmentOrchestrationRejectionCode::StudentSchoolMismatch,
                $command,
                $persistedActor,
                $tenant,
            );
        }

        if ($command->guardianAccount !== null) {
            /** @var Guardian|null $guardian */
            $guardian = Guardian::query()
                ->forSchool($tenantId)
                ->whereKey($command->guardianAccount->guardianId())
                ->first();

            if (! $guardian instanceof Guardian || $guardian->trashed()) {
                return $this->reject(
                    EnrollmentOrchestrationRejectionCode::GuardianSchoolMismatch,
                    $command,
                    $persistedActor,
                    $tenant,
                );
            }

            if (! $guardian->isActive()) {
                return $this->reject(
                    EnrollmentOrchestrationRejectionCode::GuardianInactive,
                    $command,
                    $persistedActor,
                    $tenant,
                );
            }
        }

        try {
            return DB::transaction(function () use (
                $command,
                $tenantId,
                $persistedActor,
                $accountRequested,
            ): EnrollmentOrchestrationResult {
                $enrollment = $this->enrollments->enroll($command->enrollment, $persistedActor);
                $provisioningResults = [];

                if ($command->studentAccount !== null) {
                    $studentResult = $this->provisioner->provision(
                        EnrollmentProvisioningRequest::forStudent(
                            schoolId: $tenantId,
                            enrollmentId: (string) $enrollment->getKey(),
                            actor: $persistedActor,
                            explicitSchoolRequest: true,
                            studentEvidence: $command->studentAccount->eligibilityEvidence,
                            email: $command->studentAccount->email,
                            firstName: $command->studentAccount->firstName,
                            lastName: $command->studentAccount->lastName,
                            phone: $command->studentAccount->phone,
                        ),
                    );

                    $provisioningResults[] = $studentResult;
                    $this->associateStudentAccount($command, $tenantId, $studentResult->user);
                }

                if ($command->guardianAccount !== null) {
                    $guardianResult = $this->provisioner->provision(
                        EnrollmentProvisioningRequest::forParent(
                            schoolId: $tenantId,
                            enrollmentId: (string) $enrollment->getKey(),
                            actor: $persistedActor,
                            explicitSchoolRequest: true,
                            parentRequest: $command->guardianAccount->portalAccess,
                            email: $command->guardianAccount->email,
                            firstName: $command->guardianAccount->firstName,
                            lastName: $command->guardianAccount->lastName,
                            phone: $command->guardianAccount->phone,
                        ),
                    );

                    $provisioningResults[] = $guardianResult;
                    $this->associateGuardianAccount($command, $tenantId, $guardianResult->user);
                }

                $result = new EnrollmentOrchestrationResult(
                    enrollment: $enrollment,
                    outcome: $this->outcomeForResults($provisioningResults),
                    accountRequested: $accountRequested,
                    provisioningResults: $provisioningResults,
                    reasonCodes: $this->reasonCodesForResults($provisioningResults),
                    schoolId: $tenantId,
                    actorId: (string) $persistedActor->getKey(),
                );

                $this->auditCompleted($result, $persistedActor, $tenantId);

                return $result;
            });
        } catch (EnrollmentProvisioningException $exception) {
            $result = new EnrollmentOrchestrationResult(
                enrollment: null,
                outcome: $this->outcomeForRejection($exception->reasonCode),
                accountRequested: $accountRequested,
                provisioningResults: [],
                reasonCodes: [$exception->reasonCode->value],
                schoolId: $tenantId,
                actorId: (string) $persistedActor->getKey(),
            );

            $this->auditCompleted($result, $persistedActor, $tenantId);

            return $result;
        } catch (Throwable $exception) {
            $result = new EnrollmentOrchestrationResult(
                enrollment: null,
                outcome: EnrollmentOrchestrationOutcome::ProvisioningBlocked,
                accountRequested: $accountRequested,
                provisioningResults: [],
                reasonCodes: [EnrollmentOrchestrationRejectionCode::AccountProvisioningFailed->value],
                schoolId: $tenantId,
                actorId: (string) $persistedActor->getKey(),
            );

            $this->auditCompleted($result, $persistedActor, $tenantId);

            throw $exception;
        }
    }

    private function associateStudentAccount(
        EnrollmentOrchestrationCommand $command,
        string $schoolId,
        User $user,
    ): void {
        /** @var Student|null $student */
        $student = Student::query()
            ->forSchool($schoolId)
            ->whereKey($command->enrollment->studentId)
            ->lockForUpdate()
            ->first();

        if (! $student instanceof Student || $student->trashed()) {
            throw EnrollmentProvisioningException::for(
                EnrollmentProvisioningRejectionCode::EnrollmentMismatch,
                'L’élève associé à cette inscription n’est pas disponible.',
            );
        }

        $this->associations->associateStudentAccount($student, $this->lockedUser($user, $schoolId), $schoolId);
    }

    private function associateGuardianAccount(
        EnrollmentOrchestrationCommand $command,
        string $schoolId,
        User $user,
    ): void {
        if ($command->guardianAccount === null) {
            return;
        }

        /** @var Guardian|null $guardian */
        $guardian = Guardian::query()
            ->forSchool($schoolId)
            ->whereKey($command->guardianAccount->guardianId())
            ->lockForUpdate()
            ->first();

        if (! $guardian instanceof Guardian || $guardian->trashed()) {
            throw EnrollmentProvisioningException::for(
                EnrollmentProvisioningRejectionCode::EnrollmentMismatch,
                'Le tuteur sélectionné n’est pas disponible.',
            );
        }

        if (! $guardian->isActive()) {
            throw EnrollmentProvisioningException::for(
                EnrollmentProvisioningRejectionCode::GuardianInactive,
                'Le tuteur sélectionné n’est pas actif.',
            );
        }

        $this->associations->associateGuardianAccount($guardian, $this->lockedUser($user, $schoolId), $schoolId);
    }

    private function lockedUser(User $user, string $schoolId): User
    {
        /** @var User|null $fresh */
        $fresh = User::query()
            ->whereKey($user->getKey())
            ->lockForUpdate()
            ->first();

        if (! $fresh instanceof User
            || $fresh->trashed()
            || (string) $fresh->getAttribute('school_id') !== $schoolId) {
            throw EnrollmentProvisioningException::for(
                EnrollmentProvisioningRejectionCode::EnrollmentMismatch,
                'Le compte associé n’appartient pas à cet établissement.',
            );
        }

        return $fresh;
    }

    private function reject(
        EnrollmentOrchestrationRejectionCode $reasonCode,
        EnrollmentOrchestrationCommand $command,
        ?User $actor,
        ?School $school,
    ): EnrollmentOrchestrationResult {
        $schoolId = $school instanceof School ? (string) $school->getKey() : null;

        $result = new EnrollmentOrchestrationResult(
            enrollment: null,
            outcome: EnrollmentOrchestrationOutcome::ProvisioningBlocked,
            accountRequested: $command->hasAccountRequest(),
            provisioningResults: [],
            reasonCodes: [$reasonCode->value],
            schoolId: $schoolId,
            actorId: $actor !== null ? (string) $actor->getKey() : null,
        );

        $this->auditCompleted($result, $actor, $schoolId);

        return $result;
    }

    /**
     * @param  list<EnrollmentProvisioningResult>  $results
     */
    private function outcomeForResults(array $results): EnrollmentOrchestrationOutcome
    {
        if ($results === []) {
            return EnrollmentOrchestrationOutcome::NoAccountRequested;
        }

        foreach ($results as $result) {
            if ($result->userCreated) {
                return EnrollmentOrchestrationOutcome::AccountCreated;
            }
        }

        return EnrollmentOrchestrationOutcome::AccountReused;
    }

    private function outcomeForRejection(
        EnrollmentProvisioningRejectionCode $reasonCode,
    ): EnrollmentOrchestrationOutcome {
        return match ($reasonCode) {
            EnrollmentProvisioningRejectionCode::IdentityPossible
                => EnrollmentOrchestrationOutcome::PossibleMatchRequiresReview,
            EnrollmentProvisioningRejectionCode::IdentityConflict,
            EnrollmentProvisioningRejectionCode::IdentityCandidateMismatch
                => EnrollmentOrchestrationOutcome::IdentityConflict,
            default => EnrollmentOrchestrationOutcome::ProvisioningBlocked,
        };
    }

    /**
     * @param  list<EnrollmentProvisioningResult>  $results
     * @return list<string>
     */
    private function reasonCodesForResults(array $results): array
    {
        $codes = [];

        foreach ($results as $result) {
            foreach ($result->matchReasonCodes as $code) {
                $codes[$code] = $code;
            }

            $codes[$result->deliveryBlockReason->value] = $result->deliveryBlockReason->value;
        }

        return array_values($codes);
    }

    private function auditCompleted(
        EnrollmentOrchestrationResult $result,
        ?User $actor,
        ?string $schoolId,
    ): void {
        $actorId = $actor?->getKey();
        $auditableId = $result->enrollment?->getKey() ?? $actorId ?? $schoolId ?? 'inconnu';

        $this->audit->record([
            'school_id' => $schoolId,
            'auditable_type' => Enrollment::class,
            'auditable_id' => (string) $auditableId,
            'action' => AuditAction::EnrollmentOrchestrationCompleted->value,
            'event' => 'enrollment.orchestration.'.mb_strtolower($result->outcome->value),
            'description' => 'Résultat d’orchestration de l’inscription : '.$result->outcome->label().'.',
            'new_values' => [
                'outcome' => $result->outcome->value,
                'account_requested' => $result->accountRequested,
                'reason_codes' => implode(',', $result->reasonCodes),
                'enrollment_id' => $result->enrollment?->getKey() !== null
                    ? (string) $result->enrollment->getKey()
                    : null,
                'actor_id' => $actorId !== null ? (string) $actorId : null,
                'school_id' => $schoolId,
            ],
            'user_id' => $actorId !== null ? (string) $actorId : null,
            'user_type' => $actor !== null ? User::class : null,
        ]);
    }
}
