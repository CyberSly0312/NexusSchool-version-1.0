<?php

declare(strict_types=1);

use App\Domains\School\Models\School;
use App\Domains\School\Models\SchoolAdminSetupToken;
use App\Domains\User\Enums\UserStatus;
use App\Filament\Resources\SuperAdminSchoolResource\Pages\EditSuperAdminSchool;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->schoolId = (string) \Illuminate\Support\Str::ulid();
    $domain = 'lifecycle-ui.nexusschool.test';

    \Illuminate\Support\Facades\DB::table('tenants')->insert([
        'id' => $this->schoolId,
        'uuid' => (string) \Illuminate\Support\Str::ulid(),
        'name' => 'Lifecycle UI School',
        'slug' => 'lifecycle-ui-school',
        'database' => 'school_lifecycle_ui_'.strtolower(\Illuminate\Support\Str::random(4)),
        'domain' => $domain,
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    \Illuminate\Support\Facades\DB::table('domains')->insert([
        'domain' => $domain,
        'tenant_id' => $this->schoolId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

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

function makeSchoolAdminForLifecycleUi(string $schoolId, UserStatus $status): User
{
    $admin = User::factory()->create([
        'school_id' => $schoolId,
        'status' => $status,
    ]);
    $admin->assignRole('school_admin');

    return $admin;
}

test('active school admin shows deactivate action and hides reactivate action', function (): void {
    makeSchoolAdminForLifecycleUi($this->schoolId, UserStatus::Active);

    Livewire::test(EditSuperAdminSchool::class, ['record' => $this->school->getRouteKey()])
        ->assertActionVisible('deactivate_school_admin')
        ->assertActionVisible('issue_school_admin_setup_link')
        ->assertActionVisible('initiate_school_admin_reset')
        ->assertActionHidden('reactivate_school_admin');
});

test('inactive school admin shows reactivate action and hides deactivate action', function (): void {
    makeSchoolAdminForLifecycleUi($this->schoolId, UserStatus::Inactive);

    Livewire::test(EditSuperAdminSchool::class, ['record' => $this->school->getRouteKey()])
        ->assertActionVisible('reactivate_school_admin')
        ->assertActionVisible('issue_school_admin_setup_link')
        ->assertActionHidden('deactivate_school_admin')
        ->assertActionHidden('initiate_school_admin_reset');
});

test('pending school admin shows setup link action and no reactivation action', function (): void {
    makeSchoolAdminForLifecycleUi($this->schoolId, UserStatus::Pending);

    Livewire::test(EditSuperAdminSchool::class, ['record' => $this->school->getRouteKey()])
        ->assertActionVisible('issue_school_admin_setup_link')
        ->assertActionHidden('reactivate_school_admin')
        ->assertActionHidden('deactivate_school_admin')
        ->assertActionHidden('initiate_school_admin_reset');
});

test('suspended school admin cannot use inactive reactivation action', function (): void {
    makeSchoolAdminForLifecycleUi($this->schoolId, UserStatus::Suspended);

    Livewire::test(EditSuperAdminSchool::class, ['record' => $this->school->getRouteKey()])
        ->assertActionHidden('reactivate_school_admin')
        ->assertActionHidden('deactivate_school_admin')
        ->assertActionHidden('issue_school_admin_setup_link')
        ->assertActionHidden('initiate_school_admin_reset');
});

test('no school admin means lifecycle actions are unavailable', function (): void {
    Livewire::test(EditSuperAdminSchool::class, ['record' => $this->school->getRouteKey()])
        ->assertActionVisible('provision_school_admin')
        ->assertActionHidden('deactivate_school_admin')
        ->assertActionHidden('reactivate_school_admin')
        ->assertActionHidden('issue_school_admin_setup_link')
        ->assertActionHidden('initiate_school_admin_reset')
        ->assertActionHidden('suspend_school_admin')
        ->assertActionHidden('replace_school_admin');
});

// Unauthorized actor execution is covered at service level
// (SchoolAdminLifecycleServiceTest: actor/school/tenant/role checks) and by action visibility guards.

test('setup link action redirects to capability delivery and does not expose token in notifications', function (): void {
    $admin = makeSchoolAdminForLifecycleUi($this->schoolId, UserStatus::Pending);

    $component = Livewire::test(EditSuperAdminSchool::class, ['record' => $this->school->getRouteKey()])
        ->callAction('issue_school_admin_setup_link');

    $component->assertNotNotified();

    $redirect = (string) ($component->effects['redirect'] ?? '');
    expect($redirect)
        ->toContain('/admin/remise-lien/'.$this->school->getKey().'/'.$admin->getKey())
        ->toContain('purpose=setup')
        ->toContain('#jeton=')
        ->not->toContain('?token=');

    $token = SchoolAdminSetupToken::query()->where('user_id', $admin->getKey())->latest('created_at')->first();
    expect($token)->not->toBeNull();

    if (Schema::hasTable('notifications')) {
        $this->assertDatabaseCount('notifications', 0);
    }
});

test('super admin can execute deactivate action from edit page and service rules apply', function (): void {
    $admin = makeSchoolAdminForLifecycleUi($this->schoolId, UserStatus::Active);
    $second = makeSchoolAdminForLifecycleUi($this->schoolId, UserStatus::Active);

    Livewire::test(EditSuperAdminSchool::class, ['record' => $this->school->getRouteKey()])
        ->callAction('deactivate_school_admin')
        ->assertNotified();

    $fresh = $admin->fresh();
    $freshSecond = $second->fresh();

    expect(collect([$fresh, $freshSecond])->where('status', UserStatus::Inactive)->count())->toBe(1)
        ->and(collect([$fresh, $freshSecond])->where('status', UserStatus::Active)->count())->toBe(1);
});

test('deactivate action fails server-side for last active admin and status remains active', function (): void {
    $admin = makeSchoolAdminForLifecycleUi($this->schoolId, UserStatus::Active);

    Livewire::test(EditSuperAdminSchool::class, ['record' => $this->school->getRouteKey()])
        ->callAction('deactivate_school_admin')
        ->assertNotified();

    expect($admin->fresh()->status)->toBe(UserStatus::Active);
});

