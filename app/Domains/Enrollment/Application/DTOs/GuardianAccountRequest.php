<?php

declare(strict_types=1);

namespace App\Domains\Enrollment\Application\DTOs;

use App\Domains\User\DTOs\ParentPortalAccessRequest;

/**
 * Explicit portal-access request for one server-resolved Guardian.
 *
 * This request never creates or authorizes a Guardian–Student relationship.
 * The Task 11.2 service independently verifies the selected Guardian, the
 * existing durable relationship and the Task 11.1 identity evidence.
 */
final readonly class GuardianAccountRequest
{
    public function __construct(
        public ParentPortalAccessRequest $portalAccess,
        public string $email,
        public string $firstName,
        public string $lastName,
        public ?string $phone = null,
    ) {
    }

    public function guardianId(): int|string
    {
        return $this->portalAccess->guardianId;
    }
}
