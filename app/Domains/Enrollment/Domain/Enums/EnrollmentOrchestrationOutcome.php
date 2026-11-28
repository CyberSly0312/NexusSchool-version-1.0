<?php

declare(strict_types=1);

namespace App\Domains\Enrollment\Domain\Enums;

/**
 * Privacy-safe outcomes of the Task 11.4 orchestration workflow.
 *
 * These values describe what happened to the requested account operations.
 * They never grant panel access or establish a Guardian–Student relationship.
 */
enum EnrollmentOrchestrationOutcome: string
{
    case NoAccountRequested = 'NO_ACCOUNT_REQUESTED';
    case AccountCreated = 'ACCOUNT_CREATED';
    case AccountReused = 'ACCOUNT_REUSED';
    case PossibleMatchRequiresReview = 'POSSIBLE_MATCH_REQUIRES_REVIEW';
    case IdentityConflict = 'IDENTITY_CONFLICT';
    case ProvisioningBlocked = 'PROVISIONING_BLOCKED';

    public function label(): string
    {
        return match ($this) {
            self::NoAccountRequested => 'Aucun accès demandé',
            self::AccountCreated => 'Accès créé',
            self::AccountReused => 'Accès existant réutilisé',
            self::PossibleMatchRequiresReview => 'Correspondance possible à vérifier',
            self::IdentityConflict => 'Identité ambiguë ou en conflit',
            self::ProvisioningBlocked => 'Provisionnement bloqué',
        };
    }
}
