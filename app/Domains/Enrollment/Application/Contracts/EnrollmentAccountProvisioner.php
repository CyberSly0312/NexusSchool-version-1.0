<?php

declare(strict_types=1);

namespace App\Domains\Enrollment\Application\Contracts;

use App\Domains\User\DTOs\EnrollmentProvisioningRequest;
use App\Domains\User\DTOs\EnrollmentProvisioningResult;

/**
 * Application port around the approved Task 11.2 provisioning service.
 *
 * The Enrollment orchestrator depends on this narrow contract so the concrete
 * User-domain service remains the only implementation of account creation and
 * invitation issuance.
 */
interface EnrollmentAccountProvisioner
{
    public function provision(EnrollmentProvisioningRequest $request): EnrollmentProvisioningResult;
}
