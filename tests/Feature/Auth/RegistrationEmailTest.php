<?php

use App\Models\User;
use App\Notifications\AccountCreatedNotification;
use App\Notifications\PasswordChangedByAdminNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    $this->admin = User::factory()->create(['username' => 'root']);
    $this->admin->assignRole('super_admin');
});

function registerPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'New Staff',
        'username' => 'newstaff',
        'password' => 'Secret-pass-123',
        'password_confirmation' => 'Secret-pass-123',
        'role' => 'mereja_kfl',
        'security_question' => 'First school?',
        'security_answer' => 'Answer',
    ], $overrides);
}

test('registering a user with an email sends them their credentials', function () {
    $response = actingAs($this->admin, 'sanctum')
        ->postJson('/api/register', registerPayload(['email' => 'staff@example.com']));

    $response->assertCreated();
    $user = User::where('username', 'newstaff')->firstOrFail();
    expect($user->email)->toBe('staff@example.com');
    Notification::assertSentTo($user, AccountCreatedNotification::class);
});

test('registering a user without an email sends no notification', function () {
    $response = actingAs($this->admin, 'sanctum')
        ->postJson('/api/register', registerPayload());

    $response->assertCreated();
    $user = User::where('username', 'newstaff')->firstOrFail();
    expect($user->email)->toBeNull();
    Notification::assertNothingSent();
});

test('an admin password change notifies the user when they have an email', function () {
    $target = User::factory()->create([
        'username' => 'staff2',
        'email' => 'staff2@example.com',
    ]);

    $response = actingAs($this->admin, 'sanctum')
        ->putJson("/api/admin/users/{$target->id}", [
            'password' => 'Brand-new-pass-456',
            'password_confirmation' => 'Brand-new-pass-456',
        ]);

    $response->assertOk();
    Notification::assertSentTo($target, PasswordChangedByAdminNotification::class);
});

test('an admin password change without an email sends no notification', function () {
    $target = User::factory()->create(['username' => 'staff3', 'email' => null]);

    $response = actingAs($this->admin, 'sanctum')
        ->putJson("/api/admin/users/{$target->id}", [
            'password' => 'Brand-new-pass-456',
            'password_confirmation' => 'Brand-new-pass-456',
        ]);

    $response->assertOk();
    Notification::assertNothingSent();
});
