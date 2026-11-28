# TASK-11.4 — Enrollment Orchestration & Transaction Boundaries — Implementation Report

| Field | Value |
|---|---|
| Date | 2026-11-28 |
| Scope | Connect account provisioning to the canonical enrollment path without changing enrollment semantics. |
| Governance | Owner authorization for Task 11.4 recorded. Decisions 1, 2, 3, 4, 5, 6, 8, 9 and 10 approved; Decision 7 remains **DEFERRED — NOT APPROVED**. |
| Implementation verdict | **IMPLEMENTED FOR THE APPROVED TASK 11.4 SCOPE — NOT A PRODUCTION-READY DECLARATION** |
| Overall Task 11 | **NOT COMPLETE** — Task 11.5 (delivery/activation) and Task 11.6 (final cutover) remain out of scope. |
| Migrations | None added. |
| `phpstan-baseline.neon` | Unchanged. |
| Git operations | No staging, commit, push, reset, checkout, clean, restore or stash performed. |

---

## 1. Objective and accepted boundary

Task 11.4 introduced one application-layer orchestrator that combines canonical enrollment creation with explicit, optional account requests. The canonical `CreateEnrollmentData` DTO and `CreateEnrollmentAction` enrollment semantics were not modified. No account is created unless an authorized School Admin explicitly requests it through the new form options.

The orchestrator does **not** create a Guardian–Student relationship, activate an account, deliver an invitation, select an email/SMS provider, expose a token, or introduce a manual review queue. Those boundaries remain with Tasks 11.1–11.3 and the deferred/unapproved later tasks.

## 2. Decisions applied

- **Decision 1:** a Student account is created or reused only after an explicit school-side opt-in carrying eligibility and contact evidence.
- **Decision 2:** a Guardian portal invitation is prepared only after enrollment confirmation and an explicit request naming one specific Guardian.
- **Decision 10:** School Admin account operations stay inside the narrow enrollment-linked workflow and do not bypass tenant isolation, the enrollment policy, `SchoolAdminRolePolicy`, or `UserRoleChangeService`.
- **Decision 8:** no sibling or cross-child access is inferred. Every existing relationship remains independently verified by the Task 11.3 services.
- **Decision 7:** not implemented. No responsibility taxonomy, responsibility flag, or review-state redesign was added.

## 3. Implemented behavior

### 3.1 No-account enrollment

`EnrollmentOrchestrationService::execute()` treats a command with neither account request as a normal enrollment. It calls `EnrollmentService::enroll()` only, returns `NoAccountRequested`, and never invokes the account provisioning port. The existing no-account behavior is preserved in all other respects: canonical validation, enrollment number generation, `EnrollmentCreated` dispatch, audit and history writing remain owned by the existing Enrollment application services.

### 3.2 Explicit Student account request

When `StudentAccountRequest` is present, the orchestrator passes a trusted `EnrollmentProvisioningRequest::forStudent()` to the Task 11.2 port after the enrollment exists in the same transaction. Explicit request and evidence flags are set from the command only. Role, purpose, invitation handling, identity matching, and pending-account creation remain entirely inside the Task 11.2/11.3 services.

### 3.3 Explicit Guardian portal request

When `GuardianAccountRequest` is present, the orchestrator first verifies that the selected Guardian is an active same-school record, then passes a trusted `EnrollmentProvisioningRequest::forParent()` to the port. The Task 11.2 service independently verifies the durable relationship and identity evidence. The orchestrator never creates a relationship and never infers access from an embedded guardian row.

### 3.4 Combined requests

Both explicit options may be requested in one canonical enrollment. Both provisioning calls occur inside the same outer transaction. The result reports `AccountCreated` if any account was created, `AccountReused` if all requested accounts were reused, and `NoAccountRequested` when no option was selected.

## 4. Application contracts

Created contracts and value objects:

- `EnrollmentAccountProvisioner` — narrow port around the existing Task 11.2 service.
- `EnrollmentOrchestrationCommand` — wraps the unchanged `CreateEnrollmentData` plus optional `StudentAccountRequest` and `GuardianAccountRequest`.
- `EnrollmentOrchestrationResult` — privacy-safe outcome with enrollment, outcome enum, reason codes, and server-resolved school/actor IDs.
- `StudentAccountRequest` — eligibility evidence, identity fields, and explicit opt-in data.
- `GuardianAccountRequest` — specific Guardian ID, explicit portal request/confirmation, and identity fields.
- `EnrollmentOrchestrationOutcome` — `NoAccountRequested`, `AccountCreated`, `AccountReused`, `PossibleMatchRequiresReview`, `IdentityConflict`, `ProvisioningBlocked`.
- `EnrollmentOrchestrationRejectionCode` — safe tenant, actor, ownership, and provisioning-failure reason codes.
- `EnrollmentOrchestrationException` — final domain exception carrying a safe reason code.

No caller-controlled tenant ID, actor ID, role ID, password, invitation token, token hash, or activation URL is accepted by the command. The result and `__debugInfo()` expose only safe identifiers and reason codes.

## 5. Transaction boundaries and atomicity

`EnrollmentOrchestrationService::execute()` opens one outer `DB::transaction()` around:

1. canonical `EnrollmentService::enroll()`;
2. the explicit Student provisioning call, if requested;
3. the explicit Guardian provisioning call, if requested;
4. the successful orchestration audit record.

The Task 11.2 service keeps its own nested transactions. On the same default connection those become savepoints inside the orchestrator transaction. If any required account step throws, the outer transaction rolls back the enrollment, enrollment history/audit records, created users, roles, invitations, and any simulated partial writes.

Known provisioning rejections are returned as a failed `EnrollmentOrchestrationResult` after rollback rather than propagated as raw service exceptions. This permits a French, safe presentation message while preserving the rollback. Unexpected non-provisioning exceptions are audited after rollback and re-thrown so canonical enrollment failures are not silently converted into a business outcome.

## 6. Tenant and actor resolution

The orchestrator fails closed before any write when:

- `tenant()` is not an active, non-trashed `School`;
- the command's existing enrollment `schoolId` assertion does not exactly match the tenant;
- no authenticated `User` exists;
- the authenticated actor is not a persisted active, non-trashed user;
- the actor is not a same-school `school_admin`;
- `Gate::forUser($actor)->allows('create', Enrollment::class)` is false;
- a Student account is requested for a student outside the tenant;
- a Guardian account is requested for a Guardian outside the tenant.

There is no `tenant() ?? auth()->user()?->school_id` fallback anywhere in the orchestrator or the canonical create page. `SchoolAdminRolePolicy::ALLOWED_ROLES` remains `teacher`, `secretary`, `accountant`; no student or parent role was added to generic role management.

## 7. Outcome and audit semantics

A single new `AuditAction::EnrollmentOrchestrationCompleted` action records every orchestration outcome with:

- `outcome` — one of the six safe outcome values;
- `account_requested` — boolean;
- `reason_codes` — comma-separated safe codes only;
- `enrollment_id` — server-assigned ID or null after rollback;
- `actor_id` and `school_id` — server-resolved values only.

Mapping is explicit:

| Provisioning condition | Outcome | Safe reason example |
|---|---|---|
| No account option | `NoAccountRequested` | none |
| New pending account | `AccountCreated` | `ACTIVATION_BLOCKED_PENDING_TASK_11_3`, match codes |
| Reused eligible account | `AccountReused` | same-purpose safe codes |
| `IDENTITY_POSSIBLE_MATCH` | `PossibleMatchRequiresReview` | `IDENTITY_POSSIBLE_MATCH` |
| `IDENTITY_CONFLICT` / candidate mismatch | `IdentityConflict` | `IDENTITY_CONFLICT` |
| Other provisioning or preflight denial | `ProvisioningBlocked` | `TENANT_CONTEXT_MISMATCH`, `ACTOR_NOT_AUTHORIZED`, etc. |

Success audits are written inside the transaction and therefore vanish on rollback. Failed orchestration audits are written after rollback. Task 11.2's own rejection audit is also inside the outer transaction and is correctly removed when the enrollment is rolled back.

No audit value contains an email, phone number, name-derived secret, plaintext token, token hash, activation URL, or password.

## 8. Filament integration

`EnrollmentResource::form()` gained a French "Accès associés (optionnel)" section:

- Student opt-in, email, first/last name, phone, eligibility confirmation, contact-evidence confirmation, and internal evidence reference.
- Guardian portal opt-in, a tenant-scoped Guardian selection limited to Guardians already related to the selected student, an explicit "specific Guardian" confirmation, and identity fields.

`CreateEnrollment::handleRecordCreation()` now:

1. derives `school_id` strictly from `tenant()`;
2. builds the unchanged `CreateEnrollmentData`;
3. builds the optional account DTOs;
4. delegates to `EnrollmentOrchestrationService`;
5. sends a French success notification distinguishing "no account", "created", and "reused";
6. sends a French danger notification with safe technical reason codes and aborts via `Halt` when the workflow was rolled back;
7. returns the created `Enrollment` model only on success.

`StudentEnrollmentResource` was not modified or connected to Task 11.4.

## 9. Architectural isolation

Pest architecture tests assert that:

- orchestration enums live in the Enrollment domain layer;
- the provisioning port has exactly the intended Task 11.2 implementation;
- `CreateEnrollmentAction`, Enrollment observers, models, and events do not use the port, orchestrator, or concrete provisioning service;
- Filament does not call the provisioning port or concrete service directly;
- the legacy `StudentEnrollmentResource` does not use the port, orchestrator, or concrete service.

No observer, model hook, or implicit event listener creates accounts.

## 10. Files created and modified

### Created

- `app/Domains/Enrollment/Application/Contracts/EnrollmentAccountProvisioner.php`
- `app/Domains/Enrollment/Application/DTOs/StudentAccountRequest.php`
- `app/Domains/Enrollment/Application/DTOs/GuardianAccountRequest.php`
- `app/Domains/Enrollment/Application/DTOs/EnrollmentOrchestrationCommand.php`
- `app/Domains/Enrollment/Application/DTOs/EnrollmentOrchestrationResult.php`
- `app/Domains/Enrollment/Application/Services/EnrollmentOrchestrationService.php`
- `app/Domains/Enrollment/Domain/Enums/EnrollmentOrchestrationOutcome.php`
- `app/Domains/Enrollment/Domain/Enums/EnrollmentOrchestrationRejectionCode.php`
- `app/Domains/Enrollment/Domain/Exceptions/EnrollmentOrchestrationException.php`
- `tests/Unit/Domains/Enrollment/Application/Services/EnrollmentOrchestrationServiceTest.php`
- this report

### Modified

- `app/Domains/Enrollment/EnrollmentServiceProvider.php`
- `app/Domains/User/Services/EnrollmentLinkedAccountProvisioningService.php`
- `app/Domains/System/Enums/AuditAction.php`
- `app/Domains/Enrollment/Presentation/Filament/Resources/EnrollmentResource.php`
- `app/Domains/Enrollment/Presentation/Filament/Resources/EnrollmentResource/Pages/CreateEnrollment.php`
- `tests/Arch/EnrollmentDomainArchitectureTest.php`
- `docs/docs/00_Project_Management/TASK-11.3_Guardian_Linking_Child_Level_Authorization_Report.md` — §15 addendum and status metadata only

## 11. Tests added

The focused orchestration test file covers:

- no-account enrollment with no provisioning call;
- Student created outcome and trusted request fields;
- Guardian reused outcome, explicit selection, and no new relationship;
- possible-match rollback including a simulated partial user write;
- identity-conflict rollback and distinct audit outcome;
- missing tenant, tenant mismatch, inactive school;
- unauthenticated, inactive, unauthorized actors;
- cross-school Guardian and cross-school Student blocks;
- concrete Task 11.2 port integration with both account kinds;
- port binding and unchanged school-admin role allowlist;
- absence of contact details, token/password strings in the safe result projection and orchestration audit.

The architecture test file covers the isolation rules in §9.

## 12. Validation executed

| Check | Exact command | Result |
|---|---|---|
| Focused Task 11.4 + Enrollment architecture | `php artisan test tests/Unit/Domains/Enrollment/Application/Services/EnrollmentOrchestrationServiceTest.php tests/Arch/EnrollmentDomainArchitectureTest.php` | `Tests: 30 passed (118 assertions)`, `Duration: 20.10s`, exit `0` |
| Related regressions | `php artisan test tests/Unit/Domains/Enrollment tests/Feature/Domains/Enrollment tests/Arch/EnrollmentDomainArchitectureTest.php tests/Unit/Domains/User/EnrollmentLinkedAccountProvisioningServiceTest.php tests/Unit/Domains/User/AccountProvisioningServiceTest.php tests/Unit/Domains/IdentityMatching tests/Unit/Domains/Guardian tests/Feature/Domains/Guardian tests/Arch/GuardianDomainArchitectureTest.php tests/Feature/Filament/SchoolAdminRoleAssignmentSecurityTest.php` | `Tests: 375 passed (1230 assertions)`, `Duration: 154.25s`, exit `0` |
| Pint formatting | `vendor/bin/pint --test <changed PHP files>` | `{"tool":"pint","result":"passed"}`, exit `0` |
| PHPStan / Larastan | `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | `[OK] No errors`, exit `0` |
| Full Pest suite | `php artisan test --colors=never` | Result recorded in §14 after completion |

The historical full-suite figure `2467 passed (7723 assertions)`, `865.38s`, exit `0` from prior work is retained only as context and is **not** presented as evidence for this implementation.

## 13. Deferred and partially implemented behavior

### Deferred

- Invitation delivery, activation UX, and secure link handover — Task 11.5.
- Final legacy resource cutover and full multi-tenant scenario matrix — Task 11.6.
- Decision 7 responsibility taxonomy and any manual review queue/UI/persistence.
- Cross-school identity merging or weakening global email uniqueness.

### Intentionally partial

- The orchestrator returns `AccountCreated` or `AccountReused` while Task 11.2 still records `ACTIVATION_BLOCKED_PENDING_TASK_11_3`. This is a deliberate boundary, not an activated account.
- `PossibleMatchRequiresReview` and `IdentityConflict` are safe outcomes with reason codes; no reviewer role, queue, or resolution workflow was added.
- The Filament Guardian selector lists only Guardians with an existing relationship to the selected Student; it does not authorize that relationship.

## 14. Git state and final declaration

Final observed Git state:

- Branch: `main`
- HEAD: `ef5d0571aa91e8c150cf79cc40d972ab6327527b` (`commit du 28_11`)
- `git status --porcelain=v1 -uall`:
  - ` M docs/docs/00_Project_Management/TASK-11.3_Guardian_Linking_Child_Level_Authorization_Report.md`
  - `?? docs/docs/00_Project_Management/TASK-11.4_Enrollment_Orchestration_Transaction_Boundaries_Report.md`
- `git diff --cached --name-only`: empty

An external commit with the repository owner's identity appeared after the implementation edits and before the documentation addendum. This task did not run `git add`, `git commit`, `git push`, `git reset`, `git checkout`, `git clean`, `git restore`, or `git stash`.

**Declaration:** the approved Task 11.4 implementation slice is complete and its focused, related, architecture, formatting, and static-analysis checks passed. This does **not** declare the overall Task 11 workstream, invitation delivery, activation, or production readiness complete. Task 11.5 and Task 11.6 remain required before any such claim.
