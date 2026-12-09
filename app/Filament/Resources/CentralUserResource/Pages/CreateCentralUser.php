<?php

declare(strict_types=1);

namespace App\Filament\Resources\CentralUserResource\Pages;

use App\Domains\Role\Exceptions\RoleChangeException;
use App\Domains\School\Exceptions\InitialSchoolAdminProvisioningException;
use App\Domains\School\Models\School;
use App\Domains\School\Services\InitialSchoolAdminProvisioningService;
use App\Filament\Resources\CentralUserResource;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateCentralUser extends CreateRecord
{
    protected static string $resource = CentralUserResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $roles = $this->form->getRawState()['roles'] ?? [];

        return CentralUserResource::stripPasswordForSchoolAdmin($data, is_array($roles) ? $roles : [], null);
    }

    /**
     * School Admin accounts follow the canonical provisioning lifecycle instead
     * of being written directly. That service owns the unusable initial
     * password, Pending status, activation invitation, role and permissions.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $roleIds = $this->form->getRawState()['roles'] ?? [];
        $roleIds = is_array($roleIds) ? $roleIds : [];

        if (! CentralUserResource::isSchoolAdminTarget($roleIds, null)) {
            return parent::handleRecordCreation($data);
        }

        $schoolId = trim((string) ($data['school_id'] ?? ''));
        $school = $schoolId === '' ? null : School::query()->find($schoolId);

        if (! $school instanceof School) {
            throw ValidationException::withMessages([
                'data.school_id' => 'Un établissement actif est requis pour créer un administrateur d’établissement.',
            ]);
        }

        $actor = auth()->user();

        if (! $actor instanceof User) {
            throw ValidationException::withMessages([
                'data.email' => 'Aucun administrateur actif n’est connecté.',
            ]);
        }

        try {
            $result = app(InitialSchoolAdminProvisioningService::class)->provision(
                $school,
                (string) ($data['first_name'] ?? ''),
                (string) ($data['last_name'] ?? ''),
                (string) ($data['email'] ?? ''),
                $actor,
            );
        } catch (InitialSchoolAdminProvisioningException $exception) {
            $field = match ($exception->reason) {
                InitialSchoolAdminProvisioningException::REASON_DUPLICATE_EMAIL => 'data.email',
                InitialSchoolAdminProvisioningException::REASON_INPUT => 'data.first_name',
                InitialSchoolAdminProvisioningException::REASON_EXISTING_ADMIN,
                InitialSchoolAdminProvisioningException::REASON_SCHOOL => 'data.school_id',
                default => 'data.email',
            };

            throw ValidationException::withMessages([$field => $exception->getMessage()]);
        }

        $phone = trim((string) ($data['phone'] ?? ''));

        if ($phone !== '') {
            $result->admin->forceFill(['phone' => $phone])->save();
        }

        return $result->admin;
    }

    protected function afterCreate(): void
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
