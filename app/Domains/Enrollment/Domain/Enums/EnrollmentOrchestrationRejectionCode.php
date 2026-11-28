<?php

declare(strict_types=1);

namespace App\Domains\Enrollment\Domain\Enums;

/**
 * Safe reason codes for Task 11.4 tenant, actor and ownership denials.
 */
enum EnrollmentOrchestrationRejectionCode: string
{
    case TenantContextMissing = 'TENANT_CONTEXT_MISSING';
    case TenantContextMismatch = 'TENANT_CONTEXT_MISMATCH';
    case TenantSchoolInactive = 'TENANT_SCHOOL_INACTIVE';
    case ActorNotAuthenticated = 'ACTOR_NOT_AUTHENTICATED';
    case ActorInactive = 'ACTOR_INACTIVE';
    case ActorNotAuthorized = 'ACTOR_NOT_AUTHORIZED';
    case EnrollmentSchoolMismatch = 'ENROLLMENT_SCHOOL_MISMATCH';
    case StudentSchoolMismatch = 'STUDENT_SCHOOL_MISMATCH';
    case GuardianSchoolMismatch = 'GUARDIAN_SCHOOL_MISMATCH';
    case GuardianInactive = 'GUARDIAN_INACTIVE';
    case AccountProvisioningFailed = 'ACCOUNT_PROVISIONING_FAILED';
}
