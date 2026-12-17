<?php

use App\Models\RefreshToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

beforeEach(function () {
    Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    $this->user = User::factory()->create([
        'username' => 'staffuser',
        'password' => bcrypt('Secret-pass-123'),
    ]);
});

test('login locks the username after 5 failed attempts', function () {
    for ($i = 0; $i < 5; $i++) {
        postJson('/api/login', ['username' => 'staffuser', 'password' => 'wrong'])->assertUnauthorized();
    }

    // Even a correct password is refused while the username is locked out.
    postJson('/api/login', ['username' => 'staffuser', 'password' => 'Secret-pass-123'])
        ->assertStatus(429);
});

test('refresh tokens rotate and are stored hashed', function () {
    $login = postJson('/api/login', ['username' => 'staffuser', 'password' => 'Secret-pass-123']);
    $login->assertOk();
    $plain = $login->json('refresh_token');

    // The database must hold only the hash, never the plaintext token.
    $stored = RefreshToken::firstOrFail();
    expect($stored->token)->toBe(hash('sha256', $plain))->not->toBe($plain);

    $refresh = postJson('/api/refresh', ['refresh_token' => $plain]);
    $refresh->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
    expect($refresh->json('refresh_token'))->not->toBe($plain);
    $stored->refresh();
    expect($stored->isRevoked())->toBeTrue();
});

test('reusing a rotated refresh token revokes every session', function () {
    Notification::fake();

    $login = postJson('/api/login', ['username' => 'staffuser', 'password' => 'Secret-pass-123']);
    $plain = $login->json('refresh_token');

    $rotated = postJson('/api/refresh', ['refresh_token' => $plain])->json('refresh_token');

    // Replaying the old token signals theft: it is rejected AND the new
    // token the attacker holds is revoked too.
    postJson('/api/refresh', ['refresh_token' => $plain])->assertUnauthorized();
    postJson('/api/refresh', ['refresh_token' => $rotated])->assertUnauthorized();
});

test('weak passwords are rejected at registration', function () {
    $admin = User::factory()->create(['username' => 'root']);
    $admin->assignRole('super_admin');

    \Pest\Laravel\actingAs($admin, 'sanctum')->postJson('/api/register', [
        'name' => 'Weak Pass',
        'username' => 'weakpass',
        'password' => 'alllowercase',
        'password_confirmation' => 'alllowercase',
        'role' => 'mereja_kfl',
        'security_question' => 'Q?',
        'security_answer' => 'A',
    ])->assertUnprocessable();
});
