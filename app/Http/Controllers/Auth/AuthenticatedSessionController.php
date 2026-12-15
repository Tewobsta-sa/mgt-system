<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

use App\Models\User;
use App\Models\RefreshToken;
use App\Models\ActivityLog;
use App\Notifications\SuspiciousActivityNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Cache;

class AuthenticatedSessionController extends Controller
{
    /**
     * Handle an incoming authentication request.
     */
    public function store(Request $request) 
{
    $request->validate([
        'username' => 'required|string',
        'password' => 'required'
    ]);

    // Lockout after 5 failed attempts per username for 30 minutes, mirroring
    // the forgot-password lockout. Checked before credentials so a locked
    // account gets the same response even with a correct password.
    $attemptKey = 'login_attempts:' . strtolower((string) $request->username);
    if ((int) Cache::get($attemptKey, 0) >= 5) {
        return response()->json([
            'message' => 'Too many failed attempts. Please try again in 30 minutes.',
        ], 429);
    }

    $user = User::where('username', $request->username)->first();

    // Uniform failure: never reveal whether the username or the password was wrong.
    if (!$user || !Hash::check($request->password, $user->password)) {
        $attempts = (int) Cache::get($attemptKey, 0) + 1;
        Cache::put($attemptKey, $attempts, now()->addMinutes(30));

        // The attempt that triggers the lockout is worth flagging to the owner.
        if ($attempts >= 5) {
            $this->recordSecurityEvent($user, 'login_lockout', $request, "5+ failed login attempts for '{$request->username}'");
            if ($user && $user->email) {
                $user->notify(new SuspiciousActivityNotification(
                    SuspiciousActivityNotification::EVENT_LOGIN_LOCKOUT,
                    ['ip' => $request->ip()]
                ));
            }
        }

        return response()->json(['message' => 'Invalid username or password'], 401);
    }

    Cache::forget($attemptKey);

    // Flag sign-ins from an IP this account has never used before.
    $knownIp = RefreshToken::where('user_id', $user->id)
        ->where('ip_address', $request->ip())
        ->exists();
    if (!$knownIp) {
        $this->recordSecurityEvent($user, 'new_device_login', $request, 'Login from unrecognized IP ' . $request->ip());
        if ($user->email) {
            $user->notify(new SuspiciousActivityNotification(
                SuspiciousActivityNotification::EVENT_NEW_DEVICE_LOGIN,
                ['ip' => $request->ip(), 'user_agent' => $request->userAgent()]
            ));
        }
    }

    // Create access token (short-lived - 15 minutes)
    $accessToken = $user->createToken('api_token', ['*'], now()->addMinutes(15))->plainTextToken;
    
    // Create refresh token (long-lived - 30 days)
    $refreshToken = RefreshToken::createForUser(
        $user,
        $request->header('User-Agent'),
        $request->ip(),
        $request->header('User-Agent')
    );

    $user->load('roles');

    return response()->json([
        'user' => $user,
        'role' => $user->getRoleNames()->first() ?? 'unknown',
        'access_token' => $accessToken,
        'refresh_token' => $refreshToken->plainTextToken,
        'token_type' => 'Bearer',
        'expires_in' => 900, // 15 minutes in seconds
    ]);
}


    /**
     * Refresh an access token using a refresh token.
     */
    public function refresh(Request $request)
    {
        $request->validate([
            'refresh_token' => 'required|string',
        ]);

        $refreshToken = RefreshToken::findByToken($request->refresh_token);

        if (!$refreshToken) {
            return response()->json(['message' => 'Invalid or expired refresh token'], 401);
        }

        $user = $refreshToken->user;

        // Reuse of an already-rotated token means it was likely stolen: kill
        // every session and refresh token for this user, forcing re-login.
        if ($refreshToken->isRevoked()) {
            $user->tokens()->delete();
            RefreshToken::revokeAllForUser($user);

            $this->recordSecurityEvent($user, 'session_compromised', $request, 'Revoked refresh token presented again (possible theft)');
            if ($user->email) {
                $user->notify(new SuspiciousActivityNotification(
                    SuspiciousActivityNotification::EVENT_SESSION_COMPROMISED,
                    ['ip' => $request->ip()]
                ));
            }

            return response()->json(['message' => 'Session revoked due to suspicious activity'], 401);
        }

        if ($refreshToken->isExpired()) {
            return response()->json(['message' => 'Invalid or expired refresh token'], 401);
        }

        // Rotate: revoke the old refresh token before issuing the new pair
        $refreshToken->revoke();

        // Create new access token
        $accessToken = $user->createToken('api_token', ['*'], now()->addMinutes(15))->plainTextToken;
        
        // Create new refresh token
        $newRefreshToken = RefreshToken::createForUser(
            $user,
            $request->header('User-Agent'),
            $request->ip(),
            $request->header('User-Agent')
        );

        return response()->json([
            'access_token' => $accessToken,
            'refresh_token' => $newRefreshToken->plainTextToken,
            'token_type' => 'Bearer',
            'expires_in' => 900, // 15 minutes in seconds
        ]);
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request)
    {
        // Revoke the current access token
        $request->user()->currentAccessToken()->delete();

        // Revoke all refresh tokens for this user
        RefreshToken::revokeAllForUser($request->user());

        return response()->json(['message' => 'Logged out successfully']);
    }

    /**
     * Record a security-relevant event in activity_logs. Auth routes are
     * excluded from LogCrudOperations, so these events are written here.
     */
    private function recordSecurityEvent(?User $user, string $event, Request $request, string $summary): void
    {
        ActivityLog::create([
            'user_id' => $user?->id,
            'action' => 'security',
            'model_type' => $event,
            'model_id' => $user?->id,
            'details' => [
                'event' => $event,
                'summary' => $summary,
                'username' => $request->input('username'),
                'user_agent' => $request->userAgent(),
            ],
            'ip_address' => $request->ip(),
        ]);
    }
}