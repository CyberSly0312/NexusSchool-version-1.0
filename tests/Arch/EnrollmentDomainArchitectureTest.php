<?php

declare(strict_types=1);

use App\Domains\Enrollment\Application\Contracts\EnrollmentAccountProvisioner;
use App\Domains\Enrollment\Application\Services\EnrollmentIdentityAssociationService;
use App\Domains\Enrollment\Application\Services\EnrollmentOrchestrationService;
use App\Domains\Enrollment\Domain\Enums\EnrollmentOrchestrationOutcome;
use App\Domains\Enrollment\Domain\Enums\EnrollmentOrchestrationRejectionCode;
use App\Domains\Enrollment\Domain\Enums\EnrollmentStatus;
use App\Domains\Guardian\Application\Services\GuardianChildAccessService;
use App\Domains\Guardian\Application\Services\GuardianLinkProvenance;
use App\Domains\Guardian\Application\Services\GuardianRelationshipVerificationService;
use App\Domains\Guardian\Infrastructure\Models\StudentGuardianRelationship;
use App\Domains\User\Services\EnrollmentLinkedAccountProvisioningService;

arch('enrollment domain exposes its canonical entry points')
    ->expect([
        'App\Domains\Enrollment\EnrollmentServiceProvider',
        'App\Domains\Enrollment\Application\Actions\CreateEnrollmentAction',
        'App\Domains\Enrollment\Application\DTOs\CreateEnrollmentData',
        'App\Domains\Enrollment\Application\Services\EnrollmentOrchestrationService',
        'App\Domains\Enrollment\Application\Services\EnrollmentService',
        'App\Domains\Enrollment\Domain\ValueObjects\EnrollmentNumber',
        'App\Domains\Enrollment\Infrastructure\Models\Enrollment',
        'App\Domains\Enrollment\Presentation\Filament\Resources\EnrollmentResource',
    ])
    ->toBeClasses();

arch('the enrollment status enum is defined in the domain layer')
    ->expect('App\Domains\Enrollment\Domain\Enums\EnrollmentStatus')
    ->toBeEnums();

arch('value objects are final readonly classes that never touch persistence')
    ->expect('App\Domains\Enrollment\Domain\ValueObjects')
    ->toBeFinal()
    ->toBeReadonly()
    ->not->toUse('App\Domains\Enrollment\Infrastructure')
    ->not->toUse('Illuminate\Database\Eloquent');

arch('DTOs are final readonly classes')
    ->expect('App\Domains\Enrollment\Application\DTOs')
    ->toBeFinal()
    ->toBeReadonly();

arch('actions are final classes exposing an execute method')
    ->expect('App\Domains\Enrollment\Application\Actions')
    ->toBeFinal()
    ->toHaveMethod('execute');

arch('services are facades over actions')
    ->expect('App\Domains\Enrollment\Application\Services')
    ->toBeFinal();

arch('domain events are plain classes')
    ->expect('App\Domains\Enrollment\Domain\Events')
    ->toBeClasses();

arch('the enrollment status enum defines the full lifecycle')
    ->expect(EnrollmentStatus::cases())
    ->toHaveCount(5);

arch('exceptions extend the expected base class')
    ->expect('App\Domains\Enrollment\Domain\Exceptions')
    ->toBeFinal()
    ->toExtend(RuntimeException::class);

arch('task 11.4 orchestration enums live in the domain layer')
    ->expect([
        EnrollmentOrchestrationOutcome::class,
        EnrollmentOrchestrationRejectionCode::class,
    ])
    ->toBeEnums();

arch('the account provisioning port has one concrete implementation')
    ->expect(EnrollmentLinkedAccountProvisioningService::class)
    ->toImplement(EnrollmentAccountProvisioner::class);

arch('identity association never creates, verifies or authorizes guardian relationships')
    ->expect(EnrollmentIdentityAssociationService::class)
    ->not->toUse([
        StudentGuardianRelationship::class,
        GuardianChildAccessService::class,
        GuardianRelationshipVerificationService::class,
        GuardianLinkProvenance::class,
    ]);

arch('orchestration stays out of the canonical action, observers, models and events')
    ->expect([
        'App\Domains\Enrollment\Application\Actions\CreateEnrollmentAction',
        'App\Domains\Enrollment\Infrastructure\Observers',
        'App\Domains\Enrollment\Infrastructure\Models',
        'App\Domains\Enrollment\Domain\Events',
    ])
    ->not->toUse([
        EnrollmentAccountProvisioner::class,
        EnrollmentOrchestrationService::class,
        EnrollmentLinkedAccountProvisioningService::class,
    ]);

arch('filament delegates orchestration without provisioning accounts directly')
    ->expect('App\Domains\Enrollment\Presentation\Filament')
    ->not->toUse([
        EnrollmentAccountProvisioner::class,
        EnrollmentLinkedAccountProvisioningService::class,
    ]);

arch('the legacy student enrollment resource remains outside task 11.4')
    ->expect('App\Filament\Resources\StudentEnrollmentResource')
    ->not->toUse([
        EnrollmentAccountProvisioner::class,
        EnrollmentOrchestrationService::class,
        EnrollmentLinkedAccountProvisioningService::class,
    ]);
