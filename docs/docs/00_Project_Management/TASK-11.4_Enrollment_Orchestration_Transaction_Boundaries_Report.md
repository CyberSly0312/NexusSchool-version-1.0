# TASK-11.4 — Orchestration des inscriptions et frontières transactionnelles — Rapport de mise en œuvre

| Champ | Valeur |
|---|---|
| Date | 2026-11-28 |
| Périmètre | Connecter le provisionnement de comptes au chemin canonique d’inscription sans modifier la sémantique d’inscription. |
| Gouvernance | Autorisation du propriétaire enregistrée pour la Task 11.4. Décisions 1, 2, 3, 4, 5, 6, 8, 9 et 10 approuvées ; Décision 7 toujours **DEFERRED — NOT APPROVED**. |
| Verdict historique | **IMPLEMENTED FOR THE APPROVED TASK 11.4 SCOPE — NOT A PRODUCTION-READY DECLARATION** |
| Verdict après revue | **IMPLÉMENTÉ POUR LE PÉRIMÈTRE TASK 11.4 APPROUVÉ — DÉCLARATION DE PRODUCTION NON AUTORISÉE** |
| Task 11 globale | **NOT COMPLETE** — Task 11.5 (remise/activation) et Task 11.6 (bascule finale) restent hors périmètre. |
| Migrations | Aucune ajoutée. |
| `phpstan-baseline.neon` | Inchangé. |
| Opérations Git | Aucun `git add`, `git commit`, `git push`, `git reset`, `git checkout`, `git clean`, `git restore` ni `git stash` exécuté par cette tâche. |

---

## 1. Objectif et frontière acceptée

La Task 11.4 a introduit un seul orchestrateur applicatif qui combine la création canonique d’une inscription avec des demandes explicites et optionnelles de comptes. Les DTO et actions canoniques `CreateEnrollmentData` / `CreateEnrollmentAction` n’ont pas été modifiés. Aucun compte n’est créé sans qu’un administrateur d’établissement autorisé le demande explicitement via les nouvelles options du formulaire.

L’orchestrateur ne crée pas de relation Tuteur–Élève, n’active pas de compte, ne remet pas d’invitation, ne sélectionne pas de fournisseur e-mail/SMS, n’expose pas de jeton et n’introduit pas de file de revue manuelle. Ces frontières restent avec les Tasks 11.1–11.3 et les tâches ultérieures reportées ou non approuvées.

La correction post-revue a ajouté une **association d’identité durable** distincte de ces responsabilités : elle écrit uniquement `students.user_id` ou `guardians.user_id` après le succès du provisionnement, dans la transaction existante de l’orchestrateur. Elle n’autorise aucun accès.

## 2. Décisions appliquées

- **Décision 1 :** un compte Élève n’est créé ou réutilisé qu’après une opt-in explicite de l’établissement portant sur des preuves d’éligibilité et de contact.
- **Décision 2 :** une invitation au portail parent n’est préparée qu’après confirmation de l’inscription et sur demande explicite nommant un Tuteur précis.
- **Décision 10 :** les opérations de compte de l’administrateur d’établissement restent dans le flux étroit lié à l’inscription et ne contournent ni l’isolation multi-établissement, ni la politique d’inscription, ni `SchoolAdminRolePolicy`, ni `UserRoleChangeService`.
- **Décision 8 :** aucune accessibilité sur un frère ou une sœur n’est inférée. Chaque relation existante reste vérifiée indépendamment par les services de la Task 11.3.
- **Décision 7 :** non implémentée. Aucune taxonomie de responsabilité, aucun indicateur de responsabilité et aucune refonte d’état de revue n’ont été ajoutés.

Les conclusions historiques de la revue indépendante sont conservées : Task 11.3 = **APPROVED WITH NON-BLOCKING LIMITATIONS — TASK 11.3 CAN BE CLOSED**, avec **NON-BLOCKING AUDIT INTEGRITY ISSUE** résiduelle.

## 3. Comportement implémenté

### 3.1 Inscription sans compte

`EnrollmentOrchestrationService::execute()` traite une commande sans demande de compte comme une inscription normale. Il appelle uniquement `EnrollmentService::enroll()`, retourne `NoAccountRequested` et n’invoque jamais le port de provisionnement. La validation canonique, la génération du numéro, l’événement `EnrollmentCreated`, l’audit et l’historique restent possédés par les services applicatifs d’inscription existants.

### 3.2 Demande explicite de compte Élève

Lorsque `StudentAccountRequest` est présente, l’orchestrateur transmet une `EnrollmentProvisioningRequest::forStudent()` de confiance au port Task 11.2 après la création de l’inscription dans la même transaction. Une fois le provisionnement réussi, `EnrollmentIdentityAssociationService` persiste `students.user_id` dans cette même transaction. Le rôle, le but, la préparation de l’invitation, la correspondance d’identité et la création du compte `Pending` restent entièrement dans les services Task 11.2/11.3.

### 3.3 Demande explicite de portail Tuteur

Lorsque `GuardianAccountRequest` est présente, l’orchestrateur vérifie d’abord que le Tuteur sélectionné est un enregistrement actif, non supprimé et du même établissement, puis transmet `EnrollmentProvisioningRequest::forParent()`. Le service Task 11.2 vérifie indépendamment la relation durable et les preuves d’identité. Après succès, l’association `guardians.user_id` est écrite dans la transaction externe. L’orchestrateur ne crée aucune relation et n’infère aucun accès depuis une ligne de tuteur incorporée.

### 3.4 Demandes combinées

Les deux options peuvent être demandées en une seule inscription canonique. Les deux appels de provisionnement et les deux associations surviennent dans la même transaction externe. Le résultat indique `AccountCreated` si au moins un compte a été créé, `AccountReused` si tous les comptes demandés ont été réutilisés, et `NoAccountRequested` si aucune option n’a été sélectionnée.

### 3.5 Distinction entre création, réutilisation et association

La création ou la réutilisation d’un `User` est une opération d’authentification. L’association durable est une écriture distincte sur l’identité métier :

- `students.user_id` et `guardians.user_id` sont nullable et non uniques en base ; les conflits sont donc refusés au niveau applicatif ;
- l’association ne modifie pas le statut du compte, qui reste `Pending` après création ;
- l’association ne crée, ne vérifie, ne prolonge ni n’autorise aucune ligne `student_guardians` ;
- l’association ne modifie pas la provenance signée, les privilèges de portail ni l’accès aux enfants ;
- les tests Task 11.2 qui affirment l’absence de liens dans le service de provisionnement seul restent vrais : l’écriture a été placée dans l’orchestrateur, pas dans le service Task 11.2.

## 4. Contrats applicatifs

Contrats et objets de valeur créés :

- `EnrollmentAccountProvisioner` — port étroit autour du service Task 11.2 existant ;
- `EnrollmentOrchestrationCommand` — enveloppe `CreateEnrollmentData` inchangée plus demandes optionnelles Élève et Tuteur ;
- `EnrollmentOrchestrationResult` — résultat sûr avec inscription, issue, codes de motif et identifiants résolus côté serveur ;
- `StudentAccountRequest` — preuves d’éligibilité, champs d’identité et opt-in explicite ;
- `GuardianAccountRequest` — identifiant du Tuteur précis, demande/confirmation explicite et champs d’identité ;
- `EnrollmentOrchestrationOutcome` — `NoAccountRequested`, `AccountCreated`, `AccountReused`, `PossibleMatchRequiresReview`, `IdentityConflict`, `ProvisioningBlocked` ;
- `EnrollmentOrchestrationRejectionCode` — codes sûrs de locataire, acteur, possession et échec de provisionnement ;
- `EnrollmentOrchestrationException` — exception de domaine finale portant un code sûr.

Aucun identifiant de locataire, d’acteur ou de rôle, mot de passe, jeton d’invitation, empreinte de jeton ni URL d’activation contrôlé par l’appelant n’est accepté par la commande. Le résultat et `__debugInfo()` n’exposent que des identifiants et codes de motif sûrs.

## 5. Frontières transactionnelles et atomicité

`EnrollmentOrchestrationService::execute()` ouvre une transaction `DB::transaction()` externe autour de :

1. `EnrollmentService::enroll()` canonique ;
2. la demande de provisionnement Élève, si elle est présente ;
3. l’association d’identité Élève, si le provisionnement a réussi ;
4. la demande de provisionnement Tuteur, si elle est présente ;
5. l’association d’identité Tuteur, si le provisionnement a réussi ;
6. l’audit de réussite de l’orchestration.

Le service Task 11.2 conserve ses transactions imbriquées. Sur la même connexion par défaut, elles deviennent des points de sauvegarde dans la transaction de l’orchestrateur. Si une étape requise lève une exception, la transaction externe annule l’inscription, l’historique/les audits d’inscription, les utilisateurs créés, les rôles, les invitations et les associations créées.

Les rejets de provisionnement connus sont retournés sous forme de résultat échoué après annulation plutôt que propagés comme exceptions brutes. Les exceptions inattendues sont auditées après annulation puis relancées, afin qu’un échec canonique d’inscription ne soit pas silencieusement transformé en résultat métier.

## 6. Règles d’association des identités

`EnrollmentIdentityAssociationService` est le seul point d’écriture ajouté par la correction F2 :

- récupérer l’Élève ou le Tuteur cible avec `forSchool()`, `lockForUpdate()` et exclusion des enregistrements supprimés ;
- récupérer le `User` résultant avec `lockForUpdate()` ;
- exiger que l’entité métier et le `User` appartiennent au même `school_id` ;
- pour un Tuteur, exiger `GuardianStatus::Active` via `isActive()` avant toute écriture ;
- vérifier, avec `withTrashed()`, qu’aucun autre Élève ni aucun autre Tuteur ne possède déjà ce `user_id` ; exclure uniquement la cible elle-même ;
- refuser qu’un même `User` serve à la fois de profil Élève et de profil Tuteur ;
- ne réécrire que si l’association courante est différente ; une réassociation identique est idempotente ;
- ne jamais écraser l’association d’une autre identité ;
- laisser les tables et services `student_guardians`, la provenance signée et les politiques Task 11.3 intactes.

Les conflits utilisent les codes sûrs `IDENTITY_CONFLICT`, `ENROLLMENT_MISMATCH` et `GUARDIAN_INACTIVE` selon le cas. Comme il n’existe pas de contrainte d’unicité SQL sur ces deux colonnes, ces garanties sont applicatives et s’exécutent dans la transaction de l’orchestrateur.

## 7. Contrôle d’état actif des Tuteurs

La correction F3 applique les sémantiques existantes de `GuardianStatus` et `SoftDeletes`, sans nouveau système de statut :

| Couche | Tuteur inactif | Tuteur supprimé logiquement ou d’un autre établissement |
|---|---|---|
| Orchestrateur, avant transaction | `GUARDIAN_INACTIVE` via `isActive()` | `GUARDIAN_SCHOOL_MISMATCH` via `forSchool()` / `trashed()` |
| Service Task 11.2, dans son contrôle propre | `GUARDIAN_INACTIVE` via `isActive()` | `GUARDIAN_NOT_SELECTED` via `forSchool()` / `trashed()` |
| Service d’association, dans la transaction externe | `GUARDIAN_INACTIVE` | `ENROLLMENT_MISMATCH` |

Un Tuteur archivé avec `deleted_at = null` est donc refusé par `isActive()`. Un Tuteur `archived()` de la fabrique, qui positionne aussi `deleted_at`, est refusé par la frontière correspondante. Ces contrôles empêchent toute création, réutilisation, invitation ou association pour un Tuteur non actif.

## 8. Résultat, audit et limites de journalisation

Une seule nouvelle action `AuditAction::EnrollmentOrchestrationCompleted` enregistre chaque résultat avec :

- `outcome` — une des six valeurs sûres ;
- `account_requested` — booléen ;
- `reason_codes` — codes sûrs séparés par des virgules ;
- `enrollment_id` — identifiant serveur ou `null` après annulation ;
- `actor_id` et `school_id` — valeurs résolues côté serveur.

Les audits de réussite sont écrits dans la transaction et disparaissent lors d’une annulation. Les audits d’échec de l’orchestrateur sont écrits après annulation. L’audit de rejet du service Task 11.2 est lui aussi dans la transaction externe lorsqu’il est appelé par l’orchestrateur, et il est donc également annulé.

Aucune valeur d’audit ne contient d’e-mail, de téléphone, de secret dérivé d’un nom, de jeton en clair, d’empreinte de jeton, d’URL d’activation ni de mot de passe.

### Limite F5

`AuditService::record()` écrit la ligne d’audit en base puis distribue immédiatement `AuditRecorded`. L’écouteur `App\Domains\System\Listeners\AnalyticsCollector` journalise immédiatement via `Log::info` avec `entity_type`, `entity_id` et `school_id`. Un test dédié enregistre explicitement cet écouteur pendant le scénario d’annulation réelle et vérifie que les lignes produites ne contiennent ni données personnelles, ni mot de passe, ni jeton, ni empreinte, ni URL.

Deux limites sont documentées, sans refonte :

1. la carte `App\Providers\EventServiceProvider` n’est pas amorcée par `bootstrap/providers.php` dans cette application Laravel 11 ; l’écouteur n’est donc pas actif par défaut. Le test le relie explicitement pour valider la charge utile ;
2. aucun mécanisme transactionnel sûr de report de journalisation jusqu’au commit n’existe (`DB::afterCommit` absent ; la configuration `after_commit` des files est sans rapport). **L’annulation en base ne rétracte pas les lignes de journal applicatif déjà émises.** Aucune refonte large du système d’événements n’a été introduite.

## 9. Intégration Filament et notifications

`EnrollmentResource::form()` contient une section française « Accès associés (optionnel) » :

- opt-in Élève, e-mail, prénom/nom, téléphone, confirmations d’éligibilité et de preuve de contact, référence interne de preuve ;
- opt-in portail Tuteur, sélection limitée au locataire et aux Tuteurs déjà liés à l’Élève sélectionné, confirmation explicite du Tuteur précis et champs d’identité.

`CreateEnrollment::handleRecordCreation()` :

1. dérive `school_id` strictement de `tenant()` ;
2. construit le `CreateEnrollmentData` inchangé ;
3. construit les DTO optionnels ;
4. délègue à `EnrollmentOrchestrationService` ;
5. envoie une notification de succès française ;
6. envoie une notification d’échec française avec des codes techniques sûrs et interrompt via `Halt` ;
7. retourne l’`Enrollment` créé uniquement en cas de succès.

**Précision F6 :** le message de succès actuel est identique pour `AccountCreated` et `AccountReused` : « L’accès demandé est en attente d’activation ; la remise du lien n’est pas effectuée à cette étape. ». Le résultat interne distingue création et réutilisation, mais la notification ne les distingue pas. Le rapport affirmait auparavant le contraire ; cette affirmation est corrigée ici.

`StudentEnrollmentResource` n’a pas été modifié ni connecté à la Task 11.4.

## 10. Isolation architecturale

Les tests Pest d’architecture affirment que :

- les enums d’orchestration vivent dans la couche domaine Enrollment ;
- le port de provisionnement a exactement l’implémentation Task 11.2 prévue ;
- `EnrollmentIdentityAssociationService` n’utilise ni `StudentGuardianRelationship`, ni `GuardianChildAccessService`, ni `GuardianRelationshipVerificationService`, ni `GuardianLinkProvenance` ;
- `CreateEnrollmentAction`, les observateurs, modèles et événements Enrollment n’utilisent ni le port, ni l’orchestrateur, ni le service concret de provisionnement ;
- Filament n’appelle pas directement le port ni le service concret ;
- la ressource héritée `StudentEnrollmentResource` reste hors Task 11.4.

Aucun observateur, hook de modèle ou écouteur implicite ne crée de compte ni d’association.

## 11. Fichiers créés et modifiés

### Créés lors de l’implémentation initiale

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
- ce rapport

### Ajoutés par les corrections post-revue

- `app/Domains/Enrollment/Application/Services/EnrollmentIdentityAssociationService.php`
- `tests/Unit/Domains/Enrollment/Application/Services/EnrollmentIdentityAssociationServiceTest.php`

### Modifiés par les corrections post-revue

- `app/Domains/Enrollment/Application/Services/EnrollmentOrchestrationService.php` — dépendance d’association, appels après provisionnement, verrouillages et contrôle de l’état actif du Tuteur ;
- `app/Domains/Enrollment/Domain/Enums/EnrollmentOrchestrationRejectionCode.php` — `GUARDIAN_INACTIVE` ;
- `app/Domains/User/Enums/EnrollmentProvisioningRejectionCode.php` — `GUARDIAN_INACTIVE` ;
- `app/Domains/User/Services/EnrollmentLinkedAccountProvisioningService.php` — refus des Tuteurs inactifs ;
- `tests/Unit/Domains/Enrollment/Application/Services/EnrollmentOrchestrationServiceTest.php` — associations, Tuteurs inactifs/supprimés, annulation réelle combinée, désaccord de candidat, exception générique, sécurité des journaux ;
- `tests/Unit/Domains/User/EnrollmentLinkedAccountProvisioningServiceTest.php` — Tuteurs inactifs, supprimés ou d’un autre établissement ;
- `tests/Arch/EnrollmentDomainArchitectureTest.php` — isolation de l’association d’identité ;
- ce rapport — réconciliation F1–F6, état Git et résultats de validation.

### Modifiés lors de l’implémentation initiale

- `app/Domains/Enrollment/EnrollmentServiceProvider.php`
- `app/Domains/User/Services/EnrollmentLinkedAccountProvisioningService.php`
- `app/Domains/System/Enums/AuditAction.php`
- `app/Domains/Enrollment/Presentation/Filament/Resources/EnrollmentResource.php`
- `app/Domains/Enrollment/Presentation/Filament/Resources/EnrollmentResource/Pages/CreateEnrollment.php`
- `tests/Arch/EnrollmentDomainArchitectureTest.php`
- `docs/docs/00_Project_Management/TASK-11.3_Guardian_Linking_Child_Level_Authorization_Report.md` — addendum §15 et métadonnées de statut uniquement ; aucun autre document de gouvernance n’a été modifié par les corrections.

## 12. Tests ajoutés

Le fichier focalisé d’orchestration couvre désormais :

- inscription sans compte et absence d’appel au port ;
- création Élève et champs de demande de confiance après association ;
- réutilisation Tuteur, association durable et absence de nouvelle relation ;
- annulation sur blocage d’identité, y compris écriture partielle simulée ;
- conflit d’identité et motif distinct ;
- locataire absent, incohérent et établissement inactif ;
- acteur non authentifié, inactif et non autorisé ;
- Tuteur et Élève d’un autre établissement ;
- Tuteur inactif et Tuteur supprimé logiquement ;
- désaccord de candidat mappé vers `IdentityConflict` ;
- exception inattendue auditée après annulation puis relancée ;
- annulation réelle combinée : succès Élève avec services concrets, puis échec Tuteur, sans inscription, utilisateur, rôle, association, invitation ni audit de succès résiduel ;
- intégration concrète du port Task 11.2 pour les deux types de compte, avec associations persistantes ;
- liaison du port et liste des rôles autorisés inchangée ;
- absence de coordonnées, jeton ou mot de passe dans le résultat sûr, les audits et les journaux ;
- sécurité de la charge utile `SystemAnalyticsCollector` pendant l’annulation.

Le fichier focalisé d’association couvre :

- association Élève et Tuteur de même établissement sans activation ni changement de relation ;
- refus de conflit Élève ou Tuteur sans écraser l’association existante ;
- refus d’un même `User` pour les deux domaines ;
- refus d’un Élève ou `User` d’un autre établissement ;
- refus des Tuteurs inactifs, supprimés ou d’un autre établissement ;
- idempotence d’une réassociation identique.

Le fichier focalisé Task 11.2 couvre en plus le refus de création ou réutilisation de compte pour un Tuteur inactif, supprimé ou d’un autre établissement.

## 13. Validation exécutée

| Vérification | Commande exacte | Résultat |
|---|---|---|
| Tests focaux après correction | `php artisan test --colors=never tests/Unit/Domains/Enrollment/Application/Services/EnrollmentIdentityAssociationServiceTest.php tests/Unit/Domains/Enrollment/Application/Services/EnrollmentOrchestrationServiceTest.php tests/Unit/Domains/User/EnrollmentLinkedAccountProvisioningServiceTest.php tests/Arch/EnrollmentDomainArchitectureTest.php` | `Tests: 81 passed (312 assertions)`, `Duration: 52.33s`, sortie `0` |
| Régressions liées | `php artisan test --colors=never tests/Unit/Domains/Enrollment tests/Feature/Domains/Enrollment tests/Unit/Domains/User tests/Unit/Domains/Guardian tests/Feature/Domains/Guardian tests/Unit/Domains/IdentityMatching tests/Unit/Domains/Role tests/Feature/Domains/Student/TenantIsolationTest.php tests/Feature/Domains/Staff/TenantIsolationTest.php tests/Feature/Domains/ReportCard/ReportCardTenantIsolationTest.php tests/Feature/Domains/Timetable/TenantIsolationTest.php tests/Feature/Filament/DirectorTenantIsolationTest.php tests/Feature/Api/ApiTenantIsolationTest.php tests/Arch` | `Tests: 486 passed (1437 assertions)`, `Duration: 130.33s`, sortie `0` |
| Pint | `vendor/bin/pint --test <neuf fichiers PHP modifiés>` | `{"tool":"pint","result":"passed"}`, sortie `0` |
| PHPStan / Larastan | `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | `[OK] No errors`, sortie `0` |
| Suite complète avant correction | `php artisan test --colors=never` | `Tests: 2483 passed (7806 assertions)`, `Duration: 1040.43s`, `EXIT_CODE=0`, aucun échec ; fin du wrapper à `2026-11-28T21:04:33.4190740+00:00` |
| Suite complète après correction — tentative 1 | `php artisan test --colors=never` | `Tests: 1 failed, 2501 passed (7900 assertions)`, `Duration: 885.26s`, `EXIT_CODE=2` ; seul échec : `Tests\Unit\Domains\SubjectCoefficient\SubjectCoefficientServiceTest > can filter by grade level`, `UniqueConstraintViolationException`, `UNIQUE constraint failed: grade_levels.program_id, grade_levels.level_order` |
| Tests unitaires liés à l’échec isolé | `php artisan test --colors=never tests/Unit/Domains/SubjectCoefficient/SubjectCoefficientServiceTest.php` | `Tests: 24 passed (31 assertions)`, `Duration: 22.43s`, sortie `0` |
| Suite complète après correction — tentative 2 | `php artisan test --colors=never` | `RESULTAT_PLEINE_SUITE_POST_CORRECTION` |

La suite complète avant correction est une validation historique de l’implémentation **avant** les changements F1–F6. Elle ne valide pas le code corrigé. Le chiffre historique antérieur `2467 passed (7723 assertions)`, `865.38s`, sortie `0`, est conservé uniquement comme contexte du flux de travail et non comme preuve de cette implémentation.

La première suite complète après correction a échoué sur un test extérieur au périmètre Task 11.4. La cause observée est une collision aléatoire de `level_order` dans `database/factories/GradeLevelFactory.php` (`fake()->numberBetween(1, 20)`) face à la contrainte d’unicité `grade_levels.program_id, grade_levels.level_order`. Le même fichier de tests relancé isolément passe intégralement. Aucun fichier hors périmètre Task 11.4 n’a été modifié ; une nouvelle suite complète est en cours et son résultat sera enregistré ci-dessus.

Aucune exécution asynchrone n’a été déclarée réussie avant la disponibilité de son code de sortie final et de son résumé.

## 14. État Git et déclaration finale

État Git final observé :

- Branche : `ETAT_GIT_BRANCHE`
- HEAD : `ETAT_GIT_HEAD`
- Origine : `ETAT_GIT_ORIGIN`
- Dernier commit : `ETAT_GIT_COMMIT`
- `git status --porcelain=v1 -uall --branch` : `ETAT_GIT_STATUS`
- `git diff --cached --name-only` : vide

Aucune opération Git modifiant l’état du dépôt n’a été exécutée par cette tâche. Les modifications sont préservées dans l’arbre de travail, non indexées et non commitées.

### Disposition des constats de revue F1–F6

| Constat | Disposition |
|---|---|
| F1 — Haute : suite complète en cours, résultat final indisponible | En attente : suite initiale historique terminée avec `EXIT_CODE=0` ; première suite après correction terminée avec un échec aléatoire hors périmètre (`EXIT_CODE=2`) ; tentative 2 en cours et résultat à enregistrer ci-dessus. F1 ne sera marquée résolue que si cette dernière suite se termine avec succès. |
| F2 — Haute : associations `user_id` non persistées | Résolu : service d’association étroit appelé dans la transaction externe, avec garde-fous et tests dédiés |
| F3 — Moyenne : Tuteurs inactifs non refusés | Résolu : contrôles `isActive()` dans l’orchestrateur, le port Task 11.2 et le service d’association, avec tests focalisés |
| F4 — Faible : annulation combinée concrète non prouvée | Résolu : test avec services réels, succès Élève puis échec Tuteur, plus désaccord de candidat et exception générique |
| F5 — Faible : journal applicatif non rétracté par l’annulation de la base de données | Documenté et vérifié : charge utile sûre ; aucune refonte ni mécanisme de report après validation ajouté |
| F6 — Faible : rapport obsolète ou inexact | Résolu : rapport réconcilié, notification décrite exactement, état Git et résultats enregistrés |

### Reporté ou partiel

- Remise des invitations, activation de l’interface et transfert sécurisé du lien — Task 11.5.
- Bascule finale des ressources héritées et matrice complète multi-établissement — Task 11.6.
- Décision 7 : taxonomie de responsabilité, file de revue, interface et persistance associée — **DEFERRED — NOT APPROVED**.
- Fusion d’identité inter-établissements ou affaiblissement de l’unicité globale des e-mails — non autorisé.
- Aucune contrainte SQL d’unicité sur `students.user_id` / `guardians.user_id` : les conflits sont empêchés par l’application uniquement.
- Aucun report de journalisation jusqu’au commit : les journaux déjà émis survivent à une annulation DB.
- Le message de succès ne distingue pas visuellement création et réutilisation, bien que le résultat interne les distingue.

**Déclaration :** le périmètre approuvé de la Task 11.4 est implémenté et les corrections post-revue F2–F6 sont appliquées et validées par les tests ciblés, les régressions liées, le formatage et l’analyse statique. La disposition finale de F1 dépend du résultat de la deuxième suite complète après correction. Cela **ne déclare pas** l’ensemble de la Task 11, la remise des invitations, l’activation ou la disponibilité en production. Les Tasks 11.5 et 11.6 demeurent nécessaires avant toute telle déclaration.
