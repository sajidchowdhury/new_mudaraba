<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * EnsureSuperadminTest — the login-repair command must be able to bring the
 * superadmin back in every failure mode without ever touching business data.
 */
it('creates the superadmin when the users table has no E0001 (e.g. after migrate:fresh)', function () {
    // No users seeded at all
    expect(User::count())->toBe(0);

    $this->artisan('mudaraba:ensure-superadmin')->assertSuccessful();

    $user = User::where('username', 'E0001')->first();
    expect($user)->not->toBeNull()
        ->and($user->role)->toBe('superadmin')
        ->and($user->status)->toBe('Active')
        ->and(Hash::check('Mudaraba@2026', $user->password_hash))->toBeTrue();

    // The created user can actually log in through the real login route
    $this->post(route('login'), [
        'username' => 'E0001',
        'password' => 'Mudaraba@2026',
    ])->assertRedirect();

    expect(auth()->check())->toBeTrue();
});

it('changes nothing without flags when the user exists and is healthy', function () {
    actingAsSuperadmin();

    $user = User::where('username', 'like', 'test-super-%')->first();
    $before = $user->only(['password_hash', 'status', 'role']);

    $this->artisan('mudaraba:ensure-superadmin', ['--username' => $user->username])
        ->assertSuccessful();

    expect($user->fresh()->only(['password_hash', 'status', 'role']))->toBe($before);
});

it('repairs a wrong-case status so login accepts the user', function () {
    $user = User::create([
        'username' => 'E0099',
        'email' => 'e0099@mudaraba.test',
        'password_hash' => bcrypt('Mudaraba@2026'),
        'role' => 'superadmin',
        'status' => 'active', // wrong case — login rejects it
    ]);

    // Sanity: the wrong case cannot log in
    $this->post(route('login'), [
        'username' => 'E0099',
        'password' => 'Mudaraba@2026',
    ]);
    expect(auth()->check())->toBeFalse();

    $this->artisan('mudaraba:ensure-superadmin', ['--username' => 'E0099', '--activate' => true])
        ->assertSuccessful();

    expect($user->fresh()->status)->toBe('Active');

    // Now the real login route accepts it
    $this->post(route('login'), [
        'username' => 'E0099',
        'password' => 'Mudaraba@2026',
    ])->assertRedirect();
    expect(auth()->check())->toBeTrue();
});

it('resets a forgotten password on request', function () {
    $user = User::create([
        'username' => 'E0077',
        'email' => 'e0077@mudaraba.test',
        'password_hash' => bcrypt('OldPassword123'),
        'role' => 'superadmin',
        'status' => 'Active',
    ]);

    $this->artisan('mudaraba:ensure-superadmin', [
        '--username' => 'E0077',
        '--password' => 'NewPassword123',
    ])->assertSuccessful();

    expect(Hash::check('NewPassword123', $user->fresh()->password_hash))->toBeTrue()
        ->and(Hash::check('OldPassword123', $user->fresh()->password_hash))->toBeFalse();
});

it('restores a soft-deleted user with --restore', function () {
    $user = User::create([
        'username' => 'E0055',
        'email' => 'e0055@mudaraba.test',
        'password_hash' => bcrypt('Mudaraba@2026'),
        'role' => 'superadmin',
        'status' => 'Active',
    ]);
    $user->delete();

    // Without --restore: reports only, stays deleted
    $this->artisan('mudaraba:ensure-superadmin', ['--username' => 'E0055'])->assertSuccessful();
    expect($user->fresh()->trashed())->toBeTrue();

    $this->artisan('mudaraba:ensure-superadmin', ['--username' => 'E0055', '--restore' => true])
        ->assertSuccessful();

    expect($user->fresh()->trashed())->toBeFalse();
});

it('dry-run never writes anything', function () {
    $this->artisan('mudaraba:ensure-superadmin', ['--dry-run' => true])->assertSuccessful();
    expect(User::count())->toBe(0);

    actingAsSuperadmin();
    $user = User::where('username', 'like', 'test-super-%')->first();
    $before = $user->only(['password_hash', 'status']);

    $this->artisan('mudaraba:ensure-superadmin', [
        '--username' => $user->username,
        '--password' => 'ChangedButNotWritten',
        '--activate' => true,
        '--dry-run' => true,
    ])->assertSuccessful();

    expect($user->fresh()->only(['password_hash', 'status']))->toBe($before);
});

it('refuses to set a password shorter than the login validation allows', function () {
    $this->artisan('mudaraba:ensure-superadmin', ['--password' => 'short'])
        ->assertFailed();
    expect(User::count())->toBe(0);
});
