<?php

declare(strict_types=1);

namespace App\Filament\Resources\CentralUserResource\Pages;

use App\Domains\Role\Exceptions\RoleChangeException;
use App\Domains\School\DTOs\SchoolAdminLifecycleCommand;
use App\Domains\School\Exceptions\SchoolAdminLifecycleException;
use App\Domains\School\Models\School;
use App\Domains\School\Services\SchoolAdminLifecycleService;
use App\Domains\User\Enums\UserStatus;
use App\Filament\Resources\CentralUserResource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

class EditCentralUser extends EditRecord
{
    protected static string $resource = CentralUserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('issue_school_admin_temporary_password')
                ->label('Générer un mot de passe temporaire')
                ->icon('heroicon-o-key')
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading('Générer un mot de passe temporaire')
                ->modalDescription('Un nouveau mot de passe temporaire sécurisé sera généré pour cet administrateur d’établissement. Le mot de passe précédent sera invalidé, les sessions actives seront révoquées, et le mot de passe sera affiché une seule fois. À la prochaine connexion, l’administrateur devra le remplacer avant d’accéder à l’espace école.')
                ->modalSubmitActionLabel('Générer le mot de passe temporaire')
                ->visible(fn (): bool => $this->canIssueTemporaryPassword())
                ->action(function (): void {
                    $record = $this->getRecord();
                    $actor = auth()->user();

                    if (! $record instanceof User || ! $actor instanceof User || ! $this->canIssueTemporaryPassword()) {
                        Notification::make()
                            ->title('Action impossible')
                            ->body('Le mot de passe temporaire n’a pas pu être généré.')
                            ->danger()
                            ->send();

                        return;
                    }

                    $school = School::query()->find($record->school_id);

                    if (! $school instanceof School) {
                        Notification::make()
                            ->title('Action impossible')
                            ->body('L’établissement associé à ce compte est introuvable.')
                            ->danger()
                            ->send();

                        return;
                    }

                    try {
                        $result = app(SchoolAdminLifecycleService::class)->issueTemporaryPassword(
                            new SchoolAdminLifecycleCommand($actor, $school, (string) $record->getKey()),
                        );
                    } catch (SchoolAdminLifecycleException $exception) {
                        Notification::make()
                            ->title('Action refusée')
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();

                        return;
                    } catch (\Throwable) {
                        Notification::make()
                            ->title('Action impossible')
                            ->body('Le mot de passe temporaire n’a pas pu être généré. Aucune modification n’a été conservée.')
                            ->danger()
                            ->send();

                        return;
                    }

                    session()->put('temporary_password_payload', [
                        'school_id' => (string) $school->getKey(),
                        'user_id' => (string) $result->user->getKey(),
                        'user_email' => (string) $result->user->email,
                        'school_name' => (string) $school->name,
                        'password' => $result->plainPassword,
                    ]);

                    $this->redirect(
                        route('central.temporary-password.delivery', [
                            'school' => $school->getKey(),
                            'user' => $result->user->getKey(),
                        ], false)
                    );
                }),

            DeleteAction::make(),
        ];
    }

    private function canIssueTemporaryPassword(): bool
    {
        $actor = auth()->user();
        $record = $this->getRecord();

        return $actor instanceof User
            && $actor->isActive()
            && $actor->hasRole('super_admin')
            && $record instanceof User
            && ! $record->trashed()
            && $record->school_id !== null
            && $record->hasRole('school_admin')
            && in_array($record->status, [UserStatus::Pending, UserStatus::Active, UserStatus::Inactive], true);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $record = $this->getRecord();
        $roles = $this->form->getRawState()['roles'] ?? [];

        return CentralUserResource::stripPasswordForSchoolAdmin(
            $data,
            is_array($roles) ? $roles : [],
            $record instanceof User ? $record : null,
        );
    }

    protected function afterSave(): void
    {
        $record = $this->getRecord();

        if (! $record instanceof User) {
            throw new RoleChangeException('L’utilisateur cible n’est pas disponible.');
        }

        $roleIds = $this->form->getRawState()['roles'] ?? [];

        try {
            CentralUserResource::syncRolesFromFormState($record, is_array($roleIds) ? $roleIds : []);
        } catch (RoleChangeException) {
            throw ValidationException::withMessages([
                'roles' => 'Les rôles n’ont pas pu être enregistrés. Aucune modification n’a été conservée.',
            ]);
        }
    }
}
