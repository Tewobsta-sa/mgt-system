<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Carbon\Carbon;

class RefreshToken extends Model
{
    /**
     * The plaintext token, available only immediately after creation.
     * Never persisted — the database column holds only its sha256 hash.
     */
    public ?string $plainTextToken = null;

    protected $fillable = [
        'user_id',
        'token',
        'expires_at',
        'revoked_at',
        'device_name',
        'ip_address',
        'user_agent',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    /**
     * Get the user that owns the refresh token.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Generate a new refresh token.
     */
    public static function generateToken(): string
    {
        return Str::random(64);
    }

    /**
     * Create a new refresh token for a user.
     */
    public static function createForUser(User $user, string $deviceName = null, string $ipAddress = null, string $userAgent = null): self
    {
        // Clean up expired tokens for this user. Revoked-but-unexpired rows are
        // kept so that a replayed (stolen) token can be detected.
        self::where('user_id', $user->id)
            ->where('expires_at', '<', now())
            ->delete();

        $plainTextToken = self::generateToken();

        $token = self::create([
            'user_id' => $user->id,
            'token' => self::hashToken($plainTextToken),
            'expires_at' => now()->addDays(30), // Refresh tokens expire in 30 days
            'device_name' => $deviceName,
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
        ]);

        $token->plainTextToken = $plainTextToken;

        return $token;
    }

    /**
     * Hash a plaintext token for storage/lookup.
     */
    public static function hashToken(string $plainTextToken): string
    {
        return hash('sha256', $plainTextToken);
    }

    /**
     * Find a refresh token by its plaintext value, including revoked ones
     * (needed to detect reuse of an already-rotated token).
     */
    public static function findByToken(string $plainTextToken): ?self
    {
        return self::where('token', self::hashToken($plainTextToken))->first();
    }

    /**
     * Check if the token is expired.
     */
    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    /**
     * Check if the token has been revoked (rotated, logged out, or revoked
     * because reuse was detected).
     */
    public function isRevoked(): bool
    {
        return !is_null($this->revoked_at);
    }

    /**
     * Revoke this refresh token. The row is kept (not deleted) so that a
     * later attempt to present it again can be detected as token reuse.
     */
    public function revoke(): bool
    {
        if ($this->isRevoked()) {
            return true;
        }

        $this->revoked_at = now();
        return $this->save();
    }

    /**
     * Revoke all refresh tokens for a user.
     */
    public static function revokeAllForUser(User $user): int
    {
        return self::where('user_id', $user->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }
}
