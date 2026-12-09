<?php

declare(strict_types=1);

use App\Domains\School\DTOs\SchoolAdminLifecycleCommand;
use App\Domains\School\Enums\SchoolAdminLifecycleFailure;
use App\Domains\School\Exceptions\SchoolAdminLifecycleException;
use App\Domains\School\Models\School;
use App\Domains\School\Services\SchoolAdminLifecycleService;
use App\Domains\System\Enums\AuditAction;
use App\Domains\User\Enums\AccessRevocationTrigger;
use App\Domains\User\Enums\UserStatus;
use App\Domains\User\Services\UserAccessRevocationService;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\UserInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->schoolId = makeTenant('TempPwd School', 'active', 'temppwd.nexusschool.test');
    $this->school = School::query()->findOrFail($this->schoolId);
    $this->service = app(SchoolAdminLifecycleService::class);

    foreach (['super_admin', 'school_admin', 'teacher'] as $roleName) {
        Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
    }

    $this->superAdmin = User::factory()->create([
        'school_id' => null,
        'status' => UserStatus::Active,
    ]);
    $this->superAdmin->assignRole('super_admin');
});

function makeTempPwdSchoolAdmin(string $schoolId, UserStatus $status): User
{
    $admin = User::factory()->create([
        'school_id' => $schoolId,
        'status' => $status,
        'must_change_password' => false,
    ]);
    $admin->assignRole('school_admin');

    return $admin;
}

function issueTempPwd(User $actor, School $school, User $target): string
{
    $result = app(SchoolAdminLifecycleService::class)->issueTemporaryPassword(
        new SchoolAdminLifecycleCommand($actor, $school, (string) $target->getKey()),
    );

    return $result->plainPassword;
}

test('super admin can generate temporary password for a newly created pending school admin', function (): void {
    $target = makeTempPwdSchoolAdmin($this->schoolId, UserStatus::Pending);
    $oldHash = $target->password;

    $plain = issueTempPwd($this->superAdmin, $this->school, $target);

    $target->refresh();

    expect($plain)->toBeString()->not->toBeEmpty()
        ->and($target->status)->toBe(UserStatus::Active)
        ->and($target->must_change_password)->toBeTrue()
        ->and(Hash::check($plain, $target->password))->toBeTrue()
        ->and(Hash::check('wrong-password', $target->password))->toBeFalse()
        ->and($target->password)->not->toBe($oldHash);
});

test('temporary password regeneration invalidates the previous temporary password', function (): void {
    $target = makeTempPwdSchoolAdmin($this->schoolId, UserStatus::Active);

    $first = issueTempPwd($this->superAdmin, $this->school, $target);
    $target->refresh();
    expect(Hash::check($first, $target->password))->toBeTrue();

    $second = issueTempPwd($this->superAdmin, $this->school, $target);
    $target->refresh();

    expect($second)->not->toBe($first)
        ->and(Hash::check($second, $target->password))->toBeTrue()
        ->and(Hash::check($first, $target->password))->toBeFalse()
        ->and($target->must_change_password)->toBeTrue()
        ->and($target->status)->toBe(UserStatus::Active);
});

test('school admin can authenticate with temporary password and is redirected to forced change screen', function (): void {
    $target = makeTempPwdSchoolAdmin($this->schoolId, UserStatus::Active);
    $plain = issueTempPwd($this->superAdmin, $this->school, $target);

    $response = $this->post('http://temppwd.nexusschool.test/login', [
        'email' => $target->email,
        'password' => $plain,
    ]);

    $response->assertRedirect(route('school.account.password.change-required'));
    $this->assertAuthenticatedAs($target);
});

test('school admin cannot access school dashboard before mandatory password change', function (): void {
    $target = makeTempPwdSchoolAdmin($this->schoolId, UserStatus::Active);
    $plain = issueTempPwd($this->superAdmin, $this->school, $target);

    $this->post('http://temppwd.nexusschool.test/login', [
        'email' => $target->email,
        'password' => $plain,
    ])->assertRedirect(route('school.account.password.change-required'));

    $this->get('http://temppwd.nexusschool.test/panel-select')
        ->assertRedirect(route('school.account.password.change-required'));

    $this->get('http://temppwd.nexusschool.test/school-admin')
        ->assertRedirect(route('school.account.password.change-required'));
});

test('school admin can set permanent password and then access gateway normally', function (): void {
    $target = makeTempPwdSchoolAdmin($this->schoolId, UserStatus::Active);
    $plain = issueTempPwd($this->superAdmin, $this->school, $target);

    $this->post('http://temppwd.nexusschool.test/login', [
        'email' => $target->email,
        'password' => $plain,
    ]);

    $this->post('http://temppwd.nexusschool.test/changer-mot-de-passe-obligatoire', [
        'current_password' => $plain,
        'password' => 'NouveauMotDePasse123!',
        'password_confirmation' => 'NouveauMotDePasse123!',
    ])->assertRedirect(route('school.gateway.select-panel'));

    $target->refresh();
    expect($target->must_change_password)->toBeFalse()
        ->and(Hash::check('NouveauMotDePasse123!', $target->password))->toBeTrue();

    $this->post('/logout');

    $this->post('http://temppwd.nexusschool.test/login', [
        'email' => $target->email,
        'password' => 'NouveauMotDePasse123!',
    ])->assertRedirect();

    $this->assertAuthenticatedAs($target);
});

test('temporary password issuance rejects unauthorized actor and cross-tenant target', function (): void {
    $target = makeTempPwdSchoolAdmin($this->schoolId, UserStatus::Active);

    $teacher = User::factory()->create([
        'school_id' => $this->schoolId,
        'status' => UserStatus::Active,
    ]);
    $teacher->assignRole('teacher');

    expect(fn () => app(SchoolAdminLifecycleService::class)->issueTemporaryPassword(
        new SchoolAdminLifecycleCommand($teacher, $this->school, (string) $target->getKey()),
    ))->toThrow(fn (SchoolAdminLifecycleException $e) => $e->failure === SchoolAdminLifecycleFailure::Actor);

    $otherSchoolId = makeTenant('Other School', 'active', 'other.nexusschool.test');
    $otherSchool = School::query()->findOrFail($otherSchoolId);
    $otherAdmin = makeTempPwdSchoolAdmin($otherSchoolId, UserStatus::Active);

    expect(fn () => app(SchoolAdminLifecycleService::class)->issueTemporaryPassword(
        new SchoolAdminLifecycleCommand($this->superAdmin, $this->school, (string) $otherAdmin->getKey()),
    ))->toThrow(fn (SchoolAdminLifecycleException $e) => $e->failure === SchoolAdminLifecycleFailure::Target);

    expect(Hash::check('', $target->fresh()->password))->toBeFalse();
});

test('temporary password issuance rejects suspended accounts and revokes active sessions', function (): void {
    $suspended = makeTempPwdSchoolAdmin($this->schoolId, UserStatus::Suspended);

    expect(fn () => app(SchoolAdminLifecycleService::class)->issueTemporaryPassword(
        new SchoolAdminLifecycleCommand($this->superAdmin, $this->school, (string) $suspended->getKey()),
    ))->toThrow(SchoolAdminLifecycleException::class);

    $target = makeTempPwdSchoolAdmin($this->schoolId, UserStatus::Active);
    DB::table('sessions')->insert([
        'id' => 'sess-tmp-1',
        'user_id' => $target->getKey(),
        'ip_address' => '127.0.0.1',
        'user_agent' => 'test',
        'payload' => 'payload',
        'last_activity' => now()->timestamp,
    ]);

    $plain = issueTempPwd($this->superAdmin, $this->school, $target);

    expect($plain)->not->toBeEmpty();
    $this->assertDatabaseMissing('sessions', ['id' => 'sess-tmp-1']);
});

test('temporary password generation does not expose plaintext in audit metadata or notifications', function (): void {
    $target = makeTempPwdSchoolAdmin($this->schoolId, UserStatus::Active);

    $plain = issueTempPwd($this->superAdmin, $this->school, $target);

    $audit = AuditLog::query()
        ->where('event', 'school_admin.temporary_password.issued')
        ->latest('id')
        ->first();

    expect($audit)->not->toBeNull();
    $serialized = json_encode($audit?->new_values ?? []);
    expect($serialized)->not->toContain($plain)
        ->and($serialized)->not->toContain('plain_password');

    if (Schema::hasTable('notifications')) {
        $this->assertDatabaseCount('notifications', 0);
    }
});

test('temporary password action keeps suspended account blocked at login', function (): void {
    $target = makeTempPwdSchoolAdmin($this->schoolId, UserStatus::Suspended);

    $this->post('http://temppwd.nexusschool.test/login', [
        'email' => $target->email,
        'password' => 'password',
    ])->assertSessionHasErrors('email');

    $this->assertGuest();
});


test('temporary password issuance rejects deleted school admin account', function (): void {
    $target = makeTempPwdSchoolAdmin($this->schoolId, UserStatus::Active);
    $target->delete();

    expect(fn () => app(\App\Domains\School\Services\SchoolAdminLifecycleService::class)->issueTemporaryPassword(
        new \App\Domains\School\DTOs\SchoolAdminLifecycleCommand($this->superAdmin, $this->school, (string) $target->getKey()),
    ))->toThrow(\App\Domains\School\Exceptions\SchoolAdminLifecycleException::class);
});


test('super admin can generate temporary password for an inactive school admin and account becomes active', function (): void {
    $target = makeTempPwdSchoolAdmin($this->schoolId, UserStatus::Inactive);
    $plain = issueTempPwd($this->superAdmin, $this->school, $target);
    $target->refresh();

    expect($plain)->not->toBeEmpty()
        ->and($target->status)->toBe(UserStatus::Active)
        ->and($target->must_change_password)->toBeTrue()
        ->and(Hash::check($plain, $target->password))->toBeTrue();
});
