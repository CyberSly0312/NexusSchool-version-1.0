<?php

declare(strict_types=1);

namespace App\Domains\Enrollment\Presentation\Filament\Resources\EnrollmentResource\Pages;

use App\Domains\Enrollment\Application\DTOs\CreateEnrollmentData;
use App\Domains\Enrollment\Application\DTOs\EnrollmentOrchestrationCommand;
use App\Domains\Enrollment\Application\DTOs\EnrollmentOrchestrationResult;
use App\Domains\Enrollment\Application\DTOs\GuardianAccountRequest;
use App\Domains\Enrollment\Application\DTOs\StudentAccountRequest;
use App\Domains\Enrollment\Application\Services\EnrollmentOrchestrationService;
use App\Domains\Enrollment\Domain\Enums\EnrollmentOrchestrationOutcome;
use App\Domains\Enrollment\Presentation\Filament\Resources\EnrollmentResource;
use App\Domains\User\DTOs\ParentPortalAccessRequest;
use App\Domains\User\DTOs\StudentEligibilityEvidence;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

class CreateEnrollment extends CreateRecord
{
    protected static string $resource = EnrollmentResource::class;

    protected static ?string $title = 'Nouvelle inscription';

    protected function handleRecordCreation(array $data): Model
    {
        $data['school_id'] = tenant()?->id ?? '';
        $data['enrolled_at'] = $data['enrolled_at'] ?? now()->toDateString();

        $result = app(EnrollmentOrchestrationService::class)->execute(
            new EnrollmentOrchestrationCommand(
                enrollment: CreateEnrollmentData::fromArray($data),
                studentAccount: $this->studentAccountRequest($data),
                guardianAccount: $this->guardianAccountRequest($data),
            ),
        );

        if (! $result->succeeded() || $result->enrollment === null) {
            Notification::make()
                ->title('Inscription non enregistrée')
                ->body($this->failureMessage($result))
                ->danger()
                ->send();

            throw new Halt();
        }

        Notification::make()
            ->title('Inscription enregistrée')
            ->body($this->successMessage($result))
            ->success()
            ->send();

        return $result->enrollment;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function studentAccountRequest(array $data): ?StudentAccountRequest
    {
        if (! (bool) ($data['request_student_account'] ?? false)) {
            return null;
        }

        return new StudentAccountRequest(
            eligibilityEvidence: new StudentEligibilityEvidence(
                eligibilityConfirmed: (bool) ($data['student_account_eligibility_confirmed'] ?? false),
                contactEvidenceConfirmed: (bool) ($data['student_account_contact_confirmed'] ?? false),
                evidenceReference: (string) ($data['student_account_evidence_reference'] ?? ''),
            ),
            email: (string) ($data['student_account_email'] ?? ''),
            firstName: (string) ($data['student_account_first_name'] ?? ''),
            lastName: (string) ($data['student_account_last_name'] ?? ''),
            phone: $this->optionalValue($data, 'student_account_phone'),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function guardianAccountRequest(array $data): ?GuardianAccountRequest
    {
        if (! (bool) ($data['request_guardian_portal_access'] ?? false)) {
            return null;
        }

        return new GuardianAccountRequest(
            portalAccess: new ParentPortalAccessRequest(
                guardianId: (int) ($data['guardian_account_guardian_id'] ?? 0),
                portalAccessRequested: true,
                specificGuardianConfirmed: (bool) ($data['guardian_portal_specific_confirmed'] ?? false),
            ),
            email: (string) ($data['guardian_account_email'] ?? ''),
            firstName: (string) ($data['guardian_account_first_name'] ?? ''),
            lastName: (string) ($data['guardian_account_last_name'] ?? ''),
            phone: $this->optionalValue($data, 'guardian_account_phone'),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function optionalValue(array $data, string $key): ?string
    {
        $value = trim((string) ($data[$key] ?? ''));

        return $value === '' ? null : $value;
    }

    private function successMessage(EnrollmentOrchestrationResult $result): string
    {
        return match ($result->outcome) {
            EnrollmentOrchestrationOutcome::AccountCreated,
            EnrollmentOrchestrationOutcome::AccountReused
                => 'L’accès demandé est en attente d’activation ; la remise du lien n’est pas effectuée à cette étape.',
            default => 'Aucun accès associé n’a été demandé.',
        };
    }

    private function failureMessage(EnrollmentOrchestrationResult $result): string
    {
        $message = match ($result->outcome) {
            EnrollmentOrchestrationOutcome::PossibleMatchRequiresReview
                => 'Une correspondance possible doit être vérifiée avant toute création de compte. Aucune modification n’a été conservée.',
            EnrollmentOrchestrationOutcome::IdentityConflict
                => 'L’identité fournie est ambiguë ou en conflit. Aucune modification n’a été conservée.',
            default => 'Le provisionnement lié à cette inscription a été refusé. Aucune modification n’a été conservée.',
        };

        if ($result->reasonCodes !== []) {
            $message .= ' Motif technique : '.implode(', ', $result->reasonCodes).'.';
        }

        return $message;
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
