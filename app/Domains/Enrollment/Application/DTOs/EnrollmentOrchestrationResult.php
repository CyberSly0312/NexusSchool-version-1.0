<?php

declare(strict_types=1);

namespace App\Domains\Enrollment\Application\DTOs;

use App\Domains\Enrollment\Domain\Enums\EnrollmentOrchestrationOutcome;
use App\Domains\Enrollment\Infrastructure\Models\Enrollment;
use App\Domains\User\DTOs\EnrollmentProvisioningResult;

/**
 * Privacy-safe result of the Task 11.4 orchestration workflow.
 *
 * It contains no plaintext token, password, token hash, signing material,
 * activation URL or raw contact evidence.
 */
final readonly class EnrollmentOrchestrationResult
{
    /**
     * @param  list<EnrollmentProvisioningResult>  $provisioningResults
     * @param  list<string>  $reasonCodes
     */
    public function __construct(
        public ?Enrollment $enrollment,
        public EnrollmentOrchestrationOutcome $outcome,
        public bool $accountRequested,
        public array $provisioningResults,
        public array $reasonCodes,
        public ?string $schoolId,
        public ?string $actorId,
    ) {
    }

    public function succeeded(): bool
    {
        return $this->enrollment !== null
            && in_array($this->outcome, [
                EnrollmentOrchestrationOutcome::NoAccountRequested,
                EnrollmentOrchestrationOutcome::AccountCreated,
                EnrollmentOrchestrationOutcome::AccountReused,
            ], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'enrollmentId' => $this->enrollment?->getKey(),
            'outcome' => $this->outcome->value,
            'accountRequested' => $this->accountRequested,
            'provisioningResults' => array_map(
                static fn (EnrollmentProvisioningResult $result): array => $result->__debugInfo(),
                $this->provisioningResults,
            ),
            'reasonCodes' => $this->reasonCodes,
            'schoolId' => $this->schoolId,
            'actorId' => $this->actorId,
        ];
    }
}
