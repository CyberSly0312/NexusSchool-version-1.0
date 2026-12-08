<?php

declare(strict_types=1);

namespace App\Filament\Resources\SuperAdminSchoolResource\Pages;

use App\Domains\AccountRecovery\DTOs\SchoolAdminResetCommand;
use App\Domains\AccountRecovery\Exceptions\PasswordResetException;
use App\Domains\AccountRecovery\Services\SchoolAdminPasswordResetService;
use App\Domains\School\DTOs\SchoolAdminLifecycleCommand;
use App\Domains\School\DTOs\SchoolAdminReplacementCommand;
use App\Domains\School\Enums\SchoolAdminLifecycleFailure;
use App\Domains\School\Exceptions\InitialSchoolAdminProvisioningException;
use App\Domains\School\Exceptions\SchoolAdminLifecycleException;
use App\Domains\School\Models\School;
use App\Domains\School\Services\InitialSchoolAdminProvisioningService;
use App\Domains\School\Services\SchoolAdminLifecycleService;
use App\Domains\School\Services\SchoolAdminProvisioningService;
use App\Domains\User\Enums\UserStatus;
use App\Filament\Resources\SuperAdminSchoolResource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

class EditSuperAdminSchool extends EditRecord
{
    protected static string $resource = SuperAdminSchoolResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $admin = $this->schoolAdmin();

        $data['school_admin_name_display'] = $admin instanceof User
            ? trim($admin->first_name.' '.$admin->last_name)
            : 'Aucun compte School Admin';

        $data['school_admin_email_display'] = $admin?->email ?? '—';
        $data['school_admin_status_display'] = $admin instanceof User
            ? $admin->status->label()
            : 'Non créé';

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('provision_school_admin')
                ->label('Créer l’administrateur de l’établissement')
                ->icon('heroicon-o-user-plus')
                ->color('success')
                ->modalHeading('Créer l’administrateur de l’établissement')
                ->modalDescription('Le compte sera créé en attente d’activation. Aucun mot de passe ne sera demandé ni envoyé. Un lien d’activation à usage unique sera affiché une seule fois à l’opérateur autorisé.')
                ->modalSubmitActionLabel('Créer le compte')
                ->visible(fn (): bool => $this->canProvisionSchoolAdmin())
                ->schema([
                    TextInput::make('first_name')
                        ->label('Prénom')
                        ->required()
                        ->maxLength(255),
                    TextInput::make('last_name')
                        ->label('Nom')
                        ->required()
                        ->maxLength(255),
                    TextInput::make('email')
                        ->label('Adresse e-mail')
                        ->email()
                        ->required()
                        ->maxLength(255),
                ])
                ->action(function (array $data): void {
                    $school = $this->school();

                    if (! $school instanceof School) {
                        $this->notifyProvisioningFailure('Cet établissement n’est pas disponible pour cette opération.');

                        return;
                    }

                    $firstName = trim((string) ($data['first_name'] ?? ''));
                    $lastName = trim((string) ($data['last_name'] ?? ''));
                    $email = trim((string) ($data['email'] ?? ''));

                    try {
                        $result = app(InitialSchoolAdminProvisioningService::class)->provision(
                            $school,
                            $firstName,
                            $lastName,
                            $email,
                            $this->actor(),
                        );
                    } catch (InitialSchoolAdminProvisioningException $exception) {
                        if ($exception->reason === InitialSchoolAdminProvisioningException::REASON_DUPLICATE_EMAIL) {
                            throw ValidationException::withMessages([
                                'email' => $exception->getMessage(),
                            ]);
                        }

                        $this->notifyProvisioningFailure($exception->getMessage());

                        return;
                    } catch (\Throwable) {
                        $this->notifyProvisioningFailure('Le compte n’a pas pu être créé. Aucune modification n’a été conservée.');

                        return;
                    }

                    if (! $result->created) {
                        Notification::make()
                            ->title('Administrateur déjà présent')
                            ->body('Un administrateur existe déjà pour cet établissement. Aucun doublon n’a été créé.')
                            ->warning()
                            ->send();

                        return;
                    }

                    $plainToken = $result->provisioning->invitationIssue->plainToken;

                    // The token travels only in the URL fragment: never sent to the
                    // server, never stored in session, never shown in a notification.
                    $this->redirect(
                        route('central.capability.delivery', [
                            'school' => $school->getKey(),
                            'user' => $result->admin->getKey(),
                            'purpose' => 'activation',
                        ], false).'#jeton='.rawurlencode($plainToken)
                    );
                }),

            Action::make('issue_school_admin_setup_link')
                ->label('Générer / renvoyer le lien d’activation')
                ->icon('heroicon-o-key')
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading('Générer ou renvoyer le lien d’activation')
                ->modalDescription('Un nouveau lien d’activation/configuration à usage unique sera généré. Aucun mot de passe existant ne sera affiché ni modifié. Tout lien précédent non utilisé sera révoqué. Le lien sera affiché une seule fois sur une page dédiée. Le compte restera dans son statut actuel jusqu’à l’activation par l’administrateur.')
                ->visible(fn (): bool => $this->isSuperAdminActor() && $this->recoverableSchoolAdmin() !== null)
                ->action(function (): void {
                    $school = $this->school();
                    $actor = $this->actor();
                    $target = $this->recoverableSchoolAdmin();

                    if (! $school instanceof School || ! $actor instanceof User || ! $target instanceof User) {
                        $this->notifyLifecycleFailure('Le lien d’activation n’a pas pu être généré.');

                        return;
                    }

                    try {
                        $result = app(SchoolAdminProvisioningService::class)->issueSetupLink(
                            $school,
                            $actor,
                        );
                    } catch (\Throwable) {
                        $this->notifyLifecycleFailure('Le lien d’activation n’a pas pu être généré. Aucune modification n’a été conservée.');

                        return;
                    }

                    $plainToken = $this->extractSetupToken($result->setupUrl);

                    if ($plainToken === null) {
                        $this->notifyLifecycleFailure('Le lien d’activation n’a pas pu être affiché de manière sécurisée.');

                        return;
                    }

                    // The token travels only in the URL fragment: never sent to the
                    // server, never stored in session, never shown in a notification.
                    $this->redirect(
                        route('central.capability.delivery', [
                            'school' => $school->getKey(),
                            'user' => $target->getKey(),
                            'purpose' => 'setup',
                        ], false).'#jeton='.rawurlencode($plainToken)
                    );
                }),

            Action::make('initiate_school_admin_reset')
                ->label('Réinitialiser le mot de passe')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading('Réinitialiser le mot de passe de l’administrateur')
                ->modalDescription('Le Super Admin ne choisit aucun mot de passe. Un lien à usage unique valable 24 heures sera affiché une seule fois sur une page dédiée ; l’administrateur définira lui-même son nouveau mot de passe. Aucun e-mail ni SMS n’a été envoyé.')
                ->modalSubmitActionLabel('Générer le lien de réinitialisation')
                ->visible(fn (): bool => $this->isSuperAdminActor() && $this->activeSchoolAdmin() !== null)
                ->action(function (): void {
                    $school = $this->school();
                    $actor = $this->actor();
                    $target = $this->activeSchoolAdmin();

                    if (! $school instanceof School || ! $actor instanceof User || ! $target instanceof User) {
                        $this->notifyLifecycleFailure('La réinitialisation n’a pas pu être demandée.');

                        return;
                    }

                    try {
                        $result = app(SchoolAdminPasswordResetService::class)->initiate(
                            new SchoolAdminResetCommand($actor, $school, (string) $target->getKey()),
                        );
                    } catch (PasswordResetException $exception) {
                        $this->notifyLifecycleFailure($exception->getMessage());

                        return;
                    } catch (\Throwable) {
                        $this->notifyLifecycleFailure('La réinitialisation n’a pas pu être demandée. Aucune modification n’a été conservée.');

                        return;
                    }

                    // The token travels only in the fragment of this redirect:
                    // fragments are never sent in HTTP requests or stored in
                    // the database-backed session.
                    $this->redirect(
                        route('central.capability.delivery', [
                            'school' => $school->getKey(),
                            'user' => $target->getKey(),
                            'purpose' => 'reset',
                        ], false).'#jeton='.rawurlencode($result->plainToken)
                    );
                }),

            Action::make('deactivate_school_admin')
                ->label('Désactiver l’administrateur')
                ->icon('heroicon-o-no-symbol')
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading('Désactiver l’administrateur d’établissement')
                ->modalDescription('Le compte passera au statut Inactif. Les sessions et accès actifs seront révoqués. Le dernier administrateur actif ne peut pas être désactivé sans remplacement. Cette action ne s’applique pas aux comptes en attente ou suspendus.')
                ->modalSubmitActionLabel('Désactiver le compte')
                ->visible(fn (): bool => $this->isSuperAdminActor() && $this->activeSchoolAdmin() !== null)
                ->action(function (): void {
                    $school = $this->school();
                    $actor = $this->actor();
                    $target = $this->activeSchoolAdmin();

                    if (! $school instanceof School || ! $actor instanceof User || ! $target instanceof User) {
                        $this->notifyLifecycleFailure('La désactivation n’a pas pu être effectuée.');

                        return;
                    }

                    try {
                        app(SchoolAdminLifecycleService::class)->deactivate(
                            new SchoolAdminLifecycleCommand($actor, $school, (string) $target->getKey()),
                        );
                    } catch (SchoolAdminLifecycleException $exception) {
                        $this->notifyLifecycleFailure($exception->getMessage(), $exception->failure === SchoolAdminLifecycleFailure::LastActive);

                        return;
                    } catch (\Throwable) {
                        $this->notifyLifecycleFailure('La désactivation n’a pas pu être effectuée. Aucune modification n’a été conservée.');

                        return;
                    }

                    Notification::make()
                        ->title('Administrateur désactivé')
                        ->body('Le compte est désormais inactif. Les sessions et jetons actifs ont été révoqués. L’historique du compte est conservé.')
                        ->success()
                        ->send();
                }),

            Action::make('reactivate_school_admin')
                ->label('Réactiver l’administrateur')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Réactiver l’administrateur d’établissement')
                ->modalDescription('Cette action réactive uniquement un compte Inactif. Les comptes Suspendus ou En attente ne sont pas réactivés par cette action. Les anciens accès seront révoqués par mesure de sécurité.')
                ->modalSubmitActionLabel('Réactiver le compte')
                ->visible(fn (): bool => $this->isSuperAdminActor() && $this->inactiveSchoolAdmin() !== null)
                ->action(function (): void {
                    $school = $this->school();
                    $actor = $this->actor();
                    $target = $this->inactiveSchoolAdmin();

                    if (! $school instanceof School || ! $actor instanceof User || ! $target instanceof User) {
                        $this->notifyLifecycleFailure('La réactivation n’a pas pu être effectuée.');

                        return;
                    }

                    try {
                        app(SchoolAdminLifecycleService::class)->reactivate(
                            new SchoolAdminLifecycleCommand($actor, $school, (string) $target->getKey()),
                        );
                    } catch (SchoolAdminLifecycleException $exception) {
                        $this->notifyLifecycleFailure($exception->getMessage());

                        return;
                    } catch (\Throwable) {
                        $this->notifyLifecycleFailure('La réactivation n’a pas pu être effectuée. Aucune modification n’a été conservée.');

                        return;
                    }

                    Notification::make()
                        ->title('Administrateur réactivé')
                        ->body('Le compte est de nouveau actif. Les anciens accès ont été révoqués par mesure de sécurité.')
                        ->success()
                        ->send();
                }),

            Action::make('suspend_school_admin')
                ->label('Suspendre l’administrateur')
                ->icon('heroicon-o-lock-closed')
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading('Suspendre l’administrateur d’établissement')
                ->modalDescription('Le compte sera conservé avec son historique, mais l’authentification et tous les accès actifs seront révoqués. Le dernier administrateur actif ne peut pas être suspendu sans remplacement.')
                ->modalSubmitActionLabel('Suspendre le compte')
                ->visible(fn (): bool => $this->isSuperAdminActor() && $this->activeSchoolAdmin() !== null)
                ->action(function (): void {
                    $school = $this->school();
                    $actor = $this->actor();
                    $target = $this->activeSchoolAdmin();

                    if (! $school instanceof School || ! $actor instanceof User || ! $target instanceof User) {
                        $this->notifyLifecycleFailure('La suspension n’a pas pu être effectuée.');

                        return;
                    }

                    try {
                        app(SchoolAdminLifecycleService::class)->suspend(
                            new SchoolAdminLifecycleCommand($actor, $school, (string) $target->getKey()),
                        );
                    } catch (SchoolAdminLifecycleException $exception) {
                        $this->notifyLifecycleFailure($exception->getMessage(), $exception->failure === SchoolAdminLifecycleFailure::LastActive);

                        return;
                    } catch (\Throwable) {
                        $this->notifyLifecycleFailure('La suspension n’a pas pu être effectuée. Aucune modification n’a été conservée.');

                        return;
                    }

                    Notification::make()
                        ->title('Administrateur suspendu')
                        ->body('Le compte a été conservé. Son historique et ses références restent intactes ; toutes les sessions et tous les jetons actifs ont été révoqués.')
                        ->success()
                        ->send();
                }),

            Action::make('replace_school_admin')
                ->label('Remplacer l’administrateur')
                ->icon('heroicon-o-user-circle')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Remplacer l’administrateur d’établissement')
                ->modalDescription('Un nouveau compte sera créé avec une adresse e-mail différente. L’ancien compte sera suspendu et conservé. Aucun mot de passe ne sera défini par le Super Admin. Le lien d’activation sera affiché une seule fois sur une page dédiée. Aucun e-mail ni SMS n’a été envoyé.')
                ->modalSubmitActionLabel('Créer le remplaçant')
                ->visible(fn (): bool => $this->isSuperAdminActor() && $this->activeSchoolAdmin() !== null)
                ->schema([
                    TextInput::make('first_name')
                        ->label('Prénom du remplaçant')
                        ->required()
                        ->maxLength(100),
                    TextInput::make('last_name')
                        ->label('Nom du remplaçant')
                        ->required()
                        ->maxLength(100),
                    TextInput::make('email')
                        ->label('Adresse e-mail du remplaçant')
                        ->email()
                        ->required()
                        ->maxLength(255),
                    TextInput::make('phone')
                        ->label('Téléphone')
                        ->tel()
                        ->maxLength(50)
                        ->nullable(),
                ])
                ->action(function (array $data): void {
                    $school = $this->school();
                    $actor = $this->actor();
                    $target = $this->activeSchoolAdmin();

                    if (! $school instanceof School || ! $actor instanceof User || ! $target instanceof User) {
                        $this->notifyLifecycleFailure('Le remplacement n’a pas pu être effectué.');

                        return;
                    }

                    try {
                        $result = app(SchoolAdminLifecycleService::class)->replace(
                            new SchoolAdminReplacementCommand(
                                actor: $actor,
                                school: $school,
                                targetUserId: (string) $target->getKey(),
                                firstName: (string) ($data['first_name'] ?? ''),
                                lastName: (string) ($data['last_name'] ?? ''),
                                email: (string) ($data['email'] ?? ''),
                                phone: isset($data['phone']) ? (string) $data['phone'] : null,
                            ),
                        );
                    } catch (SchoolAdminLifecycleException $exception) {
                        $this->notifyLifecycleFailure($exception->getMessage());

                        return;
                    } catch (\Throwable) {
                        $this->notifyLifecycleFailure('Le remplacement n’a pas pu être effectué. Aucune modification n’a été conservée.');

                        return;
                    }

                    $this->redirect(
                        route('central.capability.delivery', [
                            'school' => $school->getKey(),
                            'user' => $result->replacement->getKey(),
                            'purpose' => 'activation',
                        ], false).'#jeton='.rawurlencode($result->plainToken)
                    );
                }),

            DeleteAction::make(),
            ForceDeleteAction::make(),
            RestoreAction::make(),
        ];
    }

    private function school(): ?School
    {
        $record = $this->record;

        return $record instanceof School ? $record : null;
    }

    private function schoolAdmin(): ?User
    {
        $school = $this->school();

        if (! $school instanceof School) {
            return null;
        }

        return app(SchoolAdminProvisioningService::class)->findSchoolAdmin($school);
    }

    private function activeSchoolAdmin(): ?User
    {
        $school = $this->school();

        if (! $school instanceof School) {
            return null;
        }

        /** @var User|null $admin */
        $admin = User::query()
            ->where('school_id', $school->getKey())
            ->where('status', UserStatus::Active)
            ->whereHas('roles', fn ($query) => $query->where('name', SchoolAdminProvisioningService::ROLE))
            ->first();

        return $admin;
    }

    private function inactiveSchoolAdmin(): ?User
    {
        $school = $this->school();

        if (! $school instanceof School) {
            return null;
        }

        /** @var User|null $admin */
        $admin = User::query()
            ->where('school_id', $school->getKey())
            ->where('status', UserStatus::Inactive)
            ->whereHas('roles', fn ($query) => $query->where('name', SchoolAdminProvisioningService::ROLE))
            ->first();

        return $admin;
    }

    private function recoverableSchoolAdmin(): ?User
    {
        $school = $this->school();

        if (! $school instanceof School) {
            return null;
        }

        return app(SchoolAdminProvisioningService::class)->findRecoverableSchoolAdmin($school);
    }

    private function actor(): ?User
    {
        $actor = auth()->user();

        return $actor instanceof User ? $actor : null;
    }

    private function isSuperAdminActor(): bool
    {
        $actor = $this->actor();

        return $actor instanceof User
            && ! $actor->trashed()
            && $actor->isActive()
            && $actor->hasRole('super_admin');
    }

    private function canProvisionSchoolAdmin(): bool
    {
        $actor = $this->actor();
        $school = $this->school();

        if (! $actor instanceof User
            || $actor->trashed()
            || ! $actor->isActive()
            || ! $actor->hasRole('super_admin')) {
            return false;
        }

        if (! $school instanceof School || $school->trashed() || ! $school->isActive()) {
            return false;
        }

        return $this->schoolAdmin() === null;
    }

    private function notifyProvisioningFailure(string $message): void
    {
        Notification::make()
            ->title('Création impossible')
            ->body($message)
            ->danger()
            ->send();
    }

    private function notifyLifecycleFailure(string $message, bool $warning = false): void
    {
        $notification = Notification::make()
            ->title('Opération refusée')
            ->body($message);

        if ($warning) {
            $notification->warning();
        } else {
            $notification->danger();
        }

        $notification->send();
    }

    private function extractSetupToken(?string $setupUrl): ?string
    {
        if (! is_string($setupUrl) || $setupUrl === '') {
            return null;
        }

        $path = (string) parse_url($setupUrl, PHP_URL_PATH);
        $prefix = '/school-admin/setup/';

        if (! str_starts_with($path, $prefix)) {
            return null;
        }

        $token = rawurldecode(substr($path, strlen($prefix)));

        return $token !== '' ? $token : null;
    }
}
