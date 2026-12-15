<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use App\Models\ActivityLog;
use App\Models\User;
use App\Notifications\AdminBulkDeleteNotification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

class LogCrudOperations
{
    /**
     * Fields that must never be written to activity_logs — anyone who can read
     * the admin log UI must not be able to harvest credentials or secrets.
     */
    private const SENSITIVE_KEYS = [
        'password', 'password_confirmation', 'current_password',
        'new_password', 'new_password_confirmation',
        'security_answer', 'refresh_token', 'token', 'access_token',
    ];

    /**
     * A single account issuing this many successful DELETEs within the
     * window is treated as suspicious and reported to super_admins.
     */
    private const DELETE_BURST_THRESHOLD = 10;
    private const DELETE_BURST_WINDOW_MINUTES = 10;

    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        // Only log POST, PUT, PATCH, DELETE
        if (in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'])) {
            // Do not log authentication requests or log requests to avoid noise/loops
            if (!$request->is('api/login') && !$request->is('api/refresh') && !$request->is('api/admin/logs')) {
                $user = Auth::guard('sanctum')->user();

                $payload = collect($request->except(self::SENSITIVE_KEYS))
                    ->map(fn ($value) => $value instanceof \Illuminate\Http\UploadedFile
                        ? '[file: ' . $value->getClientOriginalName() . ']'
                        : $value)
                    ->all();

                $details = [
                    'url' => $request->fullUrl(),
                    'method' => $request->method(),
                    'payload' => $payload,
                    'status_code' => $response->getStatusCode(),
                ];

                ActivityLog::create([
                    'user_id' => $user ? $user->id : null,
                    'action' => $request->method(), 
                    'model_type' => 'HTTP Request', 
                    'model_id' => null,
                    'details' => $details,
                    'ip_address' => $request->ip(),
                ]);

                if ($request->method() === 'DELETE' && $user && $response->isSuccessful()) {
                    $this->trackDeleteBurst($request, $user);
                }
            }
        }

        return $response;
    }

    /**
     * Count successful DELETEs per actor in a sliding window; past the
     * threshold, alert every super_admin that has a contact email once per
     * window and record the alert in activity_logs.
     */
    private function trackDeleteBurst(Request $request, User $user): void
    {
        $window = now()->addMinutes(self::DELETE_BURST_WINDOW_MINUTES);
        $countKey = "delete_burst:{$user->id}";
        $alertedKey = "delete_burst_alerted:{$user->id}";

        $count = (int) Cache::get($countKey, 0) + 1;
        Cache::put($countKey, $count, $window);

        if ($count < self::DELETE_BURST_THRESHOLD || Cache::has($alertedKey)) {
            return;
        }

        Cache::put($alertedKey, true, $window);

        ActivityLog::create([
            'user_id' => $user->id,
            'action' => 'security',
            'model_type' => 'delete_burst',
            'model_id' => $user->id,
            'details' => [
                'event' => 'delete_burst',
                'summary' => "{$count} deletes in " . self::DELETE_BURST_WINDOW_MINUTES . " min by '{$user->username}'",
                'last_url' => $request->fullUrl(),
                'user_agent' => $request->userAgent(),
            ],
            'ip_address' => $request->ip(),
        ]);

        User::role('super_admin')->whereNotNull('email')->get()->each(function (User $admin) use ($user, $count, $request) {
            $admin->notify(new AdminBulkDeleteNotification(
                $user->name,
                $user->username,
                $count,
                self::DELETE_BURST_WINDOW_MINUTES,
                $request->fullUrl()
            ));
        });
    }
}
