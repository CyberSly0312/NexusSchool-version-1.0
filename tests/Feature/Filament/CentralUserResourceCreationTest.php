<?php

declare(strict_types=1);

use App\Domains\School\Models\School;
use App\Domains\User\Enums\UserStatus;
use App\Filament\Resources\CentralUserResource\Pages\CreateCentralUser;
use App\Filament\Resources\CentralUserResource\Pages\EditCentralUser;
use App\Models\User;
use App\Models\UserInvitation;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->schoolId = makeTenant('Central Creation School', 'active', 'central-creation.nexusschool.test');
    $this->school = School::query()->findOrFail($this->schoolId);

    $this->seed(\Database\Seeders\PermissionSeeder::class);

    foreach (['super_admin', 'school_admin', 'teacher'] as $roleName) {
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

test('central user create persists first and last name for a standard user', function (): void {
    $teacherRole = Role::query()->where('name', 'teacher')->firstOrFail();

    Livewire::test(CreateCentralUser::class)
        ->fillForm([
            'first_name' => 'Alice',
            'last_name' => 'Martin',
            'email' => 'alice.martin@example.test',
            'phone' => '+33123456789',
            'school_id' => $this->schoolId,
            'roles' => [$teacherRole->getKey()],
            'password' => 'StrongPassword1!',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $user = User::query()->where('email', 'alice.martin@example.test')->firstOrFail();

    expect($user->first_name)->toBe('Alice')
        ->and($user->last_name)->toBe('Martin')
        ->and($user->phone)->toBe('+33123456789')
        ->and((string) $user->school_id)->toBe($this->schoolId)
        ->and($user->hasRole('teacher'))->toBeTrue();

    $this->assertDatabaseHas('users', [
        'id' => $user->getKey(),
        'first_name' => 'Alice',
        'last_name' => 'Martin',
        'school_id' => $this->schoolId,
    ]);
});

test('central user create provisions a school admin through the canonical lifecycle', function (): void {
    $schoolAdminRole = Role::query()->where('name', 'school_admin')->firstOrFail();

    Livewire::test(CreateCentralUser::class)
        ->fillForm([
            'first_name' => 'Sarah',
            'last_name' => 'Admin',
            'email' => 'sarah.admin@example.test',
            'phone' => '+33987654321',
            'school_id' => $this->schoolId,
            'roles' => [$schoolAdminRole->getKey()],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $user = User::query()->where('email', 'sarah.admin@example.test')->firstOrFail();

    expect($user->first_name)->toBe('Sarah')
        ->and($user->last_name)->toBe('Admin')
        ->and($user->phone)->toBe('+33987654321')
        ->and((string) $user->school_id)->toBe($this->schoolId)
        ->and($user->status)->toBe(UserStatus::Pending)
        ->and($user->hasRole('school_admin'))->toBeTrue();

    expect(UserInvitation::query()
        ->where('user_id', $user->getKey())
        ->where('purpose', UserInvitation::PURPOSE_SCHOOL_ADMIN_INITIAL)
        ->exists())->toBeTrue();
});

test('central user create requires first and last name', function (): void {
    $teacherRole = Role::query()->where('name', 'teacher')->firstOrFail();

    Livewire::test(CreateCentralUser::class)
        ->fillForm([
            'first_name' => '',
            'last_name' => '',
            'email' => 'missing.names@example.test',
            'school_id' => $this->schoolId,
            'roles' => [$teacherRole->getKey()],
            'password' => 'StrongPassword1!',
        ])
        ->call('create')
        ->assertHasFormErrors(['first_name', 'last_name']);

    $this->assertDatabaseMissing('users', [
        'email' => 'missing.names@example.test',
    ]);
});

test('editing a school admin updates names without erasing identity fields', function (): void {
    $schoolAdminRole = Role::query()->where('name', 'school_admin')->firstOrFail();

    $admin = User::factory()->create([
        'school_id' => $this->schoolId,
        'first_name' => 'Original',
        'last_name' => 'Name',
        'status' => UserStatus::Active,
    ]);
    $admin->assignRole($schoolAdminRole);

    Livewire::test(EditCentralUser::class, ['record' => $admin->getKey()])
        ->fillForm([
            'first_name' => 'Updated',
            'last_name' => 'Identity',
            'email' => $admin->email,
            'school_id' => $this->schoolId,
            'roles' => [$schoolAdminRole->getKey()],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $admin->refresh();

    expect($admin->first_name)->toBe('Updated')
        ->and($admin->last_name)->toBe('Identity')
        ->and((string) $admin->school_id)->toBe($this->schoolId)
        ->and($admin->hasRole('school_admin'))->toBeTrue();
});
