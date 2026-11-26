<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

test('guest cannot access settings', function () {
    $this->get('/settings')->assertRedirect('/login');

    $this->assertGuest();
});

test('public registration is disabled', function () {
    $this->get('/register')->assertNotFound();

    $this->post('/register', [
        'name' => 'Intruder',
        'email' => 'intruder@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertNotFound();

    $this->assertDatabaseCount('users', 0);
});

test('admin command does not reset existing password', function () {
    $this->artisan('wahabuddy:admin')
        ->expectsQuestion('Name', 'Admin')
        ->expectsQuestion('Email address', 'admin@example.com')
        ->expectsQuestion('Password', 'original-password')
        ->expectsOutputToContain('Admin account created');

    $user = User::where('email', 'admin@example.com')->firstOrFail();
    $originalHash = $user->password;

    expect(Hash::check('original-password', $originalHash))->toBeTrue();
    expect($user->email_verified_at)->not->toBeNull();

    // Re-running the command must not silently change the stored password.
    $this->artisan('wahabuddy:admin')
        ->expectsQuestion('Name', 'Admin')
        ->expectsQuestion('Email address', 'admin@example.com')
        ->expectsOutputToContain('already exists')
        ->assertSuccessful();

    expect($user->fresh()->password)->toBe($originalHash);
    expect(Hash::check('original-password', $user->fresh()->password))->toBeTrue();
    $this->assertDatabaseCount('users', 1);
});
