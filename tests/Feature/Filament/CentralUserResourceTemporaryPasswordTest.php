<?php

declare(strict_types=1);

use App\Domains\School\Models\School;
use App\Domains\User\Enums\UserStatus;
use App\Filament\Resources\CentralUserResource\Pages\EditCentralUser;
use App\Filament\Resources\CentralUserResource\Pages\ListCentralUsers;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->schoolId = (string) Str::ulid();
    $domain = 'central-users.nexusschool.test';

    DB::table('tenants')->insert([
        'id' => $this->schoolId,
        'uuid' => (string) Str::ulid(),
        'name' => 'Central Users School',
        'slug' => 'central-users-school',
        'database' => 'school_central_users_'.strtolower(Str::random(4)),
        'domain' => $domain,
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('domains')->insert([
        'domain' => $domain,
        'tenant_id' => $this->schoolId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->school = School::query()->findOrFail($this->schoolId);

    $this->seed(\Database\Seeders\PermissionSeeder::class);

    foreach (['super_admin', 'school_admin', 'teacher', 'student', 'guardian'] as $roleName) {
        Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
    }

    $this->superAdmin = User::factory()->create([
        'school_id' => null,
        'status' => UserStatus::Active,
    ]);
    $this->superAdmin->assignRole('super_admin');

    $this->actingAs($this->superAdmin);
    Filament::setServingStatus();
    Filament::setCurrentPanel('super-admin');
});

function makeManagedUser(string $schoolId, string $role, UserStatus $status, bool $trashed = false): User
{
    $user = User::factory()->create([
        'school_id' => $schoolId,
        'status' => $status,
        'must_change_password' => false,
    ]);
    $user->assignRole($role);

    if ($trashed) {
        $user->delete();
    }

    return $user;
}

test('central user edit page shows temporary password action for eligible school admin', function (): void {
    $admin = makeManagedUser($this->schoolId, 'school_admin', UserStatus::Active);

    Livewire::test(EditCentralUser::class, ['record' => $admin->getKey()])
        ->assertActionVisible('issue_school_admin_temporary_password');
});

test('central user list shows temporary password action for eligible school admin', function (): void {
    $admin = makeManagedUser($this->schoolId, 'school_admin', UserStatus::Pending);

    Livewire::test(ListCentralUsers::class)
        ->assertTableActionVisible('issue_school_admin_temporary_password', $admin);
});

test('temporary password action is hidden for non school admin users', function (): void {
    $teacher = makeManagedUser($this->schoolId, 'teacher', UserStatus::Active);
    $student = makeManagedUser($this->schoolId, 'student', UserStatus::Active);
    $guardian = makeManagedUser($this->schoolId, 'guardian', UserStatus::Active);

    $editTeacher = Livewire::test(EditCentralUser::class, ['record' => $teacher->getKey()])
        ->assertActionHidden('issue_school_admin_temporary_password');
    Livewire::test(EditCentralUser::class, ['record' => $student->getKey()])
        ->assertActionHidden('issue_school_admin_temporary_password');
    Livewire::test(EditCentralUser::class, ['record' => $guardian->getKey()])
        ->assertActionHidden('issue_school_admin_temporary_password');

    Livewire::test(ListCentralUsers::class)
        ->assertTableActionHidden('issue_school_admin_temporary_password', $teacher)
        ->assertTableActionHidden('issue_school_admin_temporary_password', $student)
        ->assertTableActionHidden('issue_school_admin_temporary_password', $guardian);

    expect($editTeacher)->not->toBeNull();
});

test('temporary password action is hidden for suspended school admin', function (): void {
    $suspended = makeManagedUser($this->schoolId, 'school_admin', UserStatus::Suspended);

    Livewire::test(EditCentralUser::class, ['record' => $suspended->getKey()])
        ->assertActionHidden('issue_school_admin_temporary_password');

    Livewire::test(ListCentralUsers::class)
        ->assertTableActionHidden('issue_school_admin_temporary_password', $suspended);
});

test('central user action generates temporary password via existing service and redirects to one-time delivery', function (): void {
    $admin = makeManagedUser($this->schoolId, 'school_admin', UserStatus::Pending);

    $component = Livewire::test(EditCentralUser::class, ['record' => $admin->getKey()])
        ->callAction('issue_school_admin_temporary_password');

    $redirect = (string) ($component->effects['redirect'] ?? '');
    expect($redirect)
        ->toContain('/admin/mot-de-passe-temporaire/'.$this->school->getKey().'/'.$admin->getKey())
        ->not->toContain('password=')
        ->not->toContain('token=');

    $admin->refresh();
    expect($admin->status)->toBe(UserStatus::Active)
        ->and($admin->must_change_password)->toBeTrue();

    if (Schema::hasTable('notifications')) {
        $this->assertDatabaseCount('notifications', 0);
    }
});

test('central user edit and list show temporary password action for inactive school admin', function (): void {
    $admin = makeManagedUser($this->schoolId, 'school_admin', UserStatus::Inactive);

    Livewire::test(EditCentralUser::class, ['record' => $admin->getKey()])
        ->assertActionVisible('issue_school_admin_temporary_password');

    Livewire::test(ListCentralUsers::class)
        ->assertTableActionVisible('issue_school_admin_temporary_password', $admin);
});

test('temporary password action is not available for soft-deleted school admin in list and is rejected by service', function (): void {
    $admin = makeManagedUser($this->schoolId, 'school_admin', UserStatus::Active);
    $admin->delete();

    Livewire::test(ListCentralUsers::class)
        ->assertCanNotSeeTableRecords([$admin]);

    expect(fn () => app(\App\Domains\School\Services\SchoolAdminLifecycleService::class)->issueTemporaryPassword(
        new \App\Domains\School\DTOs\SchoolAdminLifecycleCommand($this->superAdmin, $this->school, (string) $admin->getKey()),
    ))->toThrow(\App\Domains\School\Exceptions\SchoolAdminLifecycleException::class);
});

// Unauthorized invocation is blocked server-side by SchoolAdminLifecycleService
// (tests/Feature/AccountRecovery/SchoolAdminTemporaryPasswordTest.php covers actor/tenant/suspended rejection).
