<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\ProgramType;
use App\Services\SystemInitializationService;
use App\Services\AdminManagementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use App\Models\RefreshToken;
use App\Models\ActivityLog;
use App\Notifications\SuspiciousActivityNotification;
use App\Notifications\EmailChangedNotification;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;

class RegisteredUserController extends Controller
{
    /**
     * Handle an incoming registration request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request)
    {
        try {
            // Check if system needs initialization
            if (SystemInitializationService::needsInitialization()) {
                return response()->json([
                    'error' => 'System needs initialization. Please use /api/system/initialize endpoint to create the first admin user.'
                ], 400);
            }
            
            $request->validate([
                'name' => 'required|string|max:255',
                'username' => 'required|string|unique:users',
                'email' => 'nullable|email|max:255|unique:users,email',
                'password' => ['required', 'string', Password::min(8)->letters()->numbers()->mixedCase(), 'confirmed'],
                'role' => 'required|string|in:super_admin,yesew_habt,tmhrt_kfl,mezmur_kfl,mereja_kfl,teacher',
                'security_question' => 'required|string|max:255',
                'security_answer' => 'required|string|max:255',
                'program_type_ids' => 'nullable|array',
                'program_type_ids.*' => 'exists:program_types,id',
            ]);

            $user = $request->user();
            if (!$user) {
                return response()->json(['error' => 'Unauthenticated user'], 401);
            }

            $targetRole = $request->role;

            // Super admin can register any allowed role; tmhrt_kfl can register teachers only.
            $canRegister = $user->hasRole('super_admin') ||
                ($user->hasRole('tmhrt_kfl') && $targetRole === 'teacher');

            if (!$canRegister) {
                return response()->json(['error' => 'ተጠቃሚዎችን መመዝገብ የሚችለው የበላይ አስተዳዳሪ (Super Admin) ወይም ትምህርት ክፍል (Tmhrt Kfl) ለመምህራን ብቻ ነው።'], 403);
            }

            // Ensure the target role exists before assigning it
            Role::firstOrCreate(['name' => $targetRole, 'guard_name' => 'web']);

            $newUser = User::create([
                'name' => $request->name,
                'username' => $request->username,
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'security_question' => $request->security_question,
                'security_answer' => Hash::make($request->security_answer),
            ]);
            $newUser->assignRole($targetRole);

            if ($request->filled('program_type_ids')) {
                $newUser->programTypes()->sync($request->program_type_ids);
            }

            // Optional contact email: send the new user their credentials.
            if ($newUser->email) {
                $newUser->notify(
                    new \App\Notifications\AccountCreatedNotification(
                        $request->password,
                        $targetRole,
                        $request->security_question,
                        $request->security_answer,
                    )
                );
            }

            return response()->json(['message' => 'User registered successfully'], 201);
        } catch (\Exception $e) {
            \Log::error('Registration Error: ' . $e->getMessage());
            return response()->json([
                'error' => 'We could not create the account right now. Please try again, or contact your administrator if the problem continues.'
            ], 500);
        }
    }


    private function allowedToRegister($role)
    {
        return match ($role) {
            'super_admin' => [
                'super_admin',
                'yesew_habt',
                'tmhrt_kfl',
                'mezmur_kfl',
                'mereja_kfl',
                'teacher',
            ],
            'tmhrt_kfl' => ['teacher'],
            default => []
        };
    }

    /**
     * Return allowed program_type IDs based on admin role.
     */
    private function allowedProgramTypeIdsForAdmin($adminRole)
        {
            $allProgramTypesRaw = ProgramType::pluck('id', 'name')->toArray();
            $allProgramTypes = [];
            foreach ($allProgramTypesRaw as $name => $id) {
                $allProgramTypes[strtolower($name)] = $id;
            }

            \Log::info('All Program Types:', $allProgramTypes);

            return match ($adminRole) {
                'tmhrt_office_admin' => [
                    $allProgramTypes['regular'] ?? null,
                    $allProgramTypes['young'] ?? null
                ],
                'young_tmhrt_admin' => isset($allProgramTypes['young']) ? [$allProgramTypes['young']] : [],
                'distance_admin' => isset($allProgramTypes['distance']) ? [$allProgramTypes['distance']] : [],
                'super_admin' => array_values($allProgramTypes),
                default => []
            };
}



    public function forgotPassword(Request $request)
    {
        $request->validate([
            'username' => 'required|string',
            'security_answer' => 'required|string',
            'new_password' => ['required', 'string', Password::min(8)->letters()->numbers()->mixedCase(), 'confirmed'],
        ]);

        // Lockout after 5 failed answers per username for 30 minutes.
        $attemptKey = 'forgot_pw_attempts:' . strtolower((string) $request->username);
        if ((int) \Illuminate\Support\Facades\Cache::get($attemptKey, 0) >= 5) {
            return response()->json([
                'error' => 'Too many failed attempts. Please try again in 30 minutes.',
            ], 429);
        }

        $user = User::where('username', $request->username)->first();

        // Uniform failure: same response for unknown user or wrong answer.
        if (!$user || !Hash::check($request->security_answer, (string) $user?->security_answer)) {
            \Illuminate\Support\Facades\Cache::put(
                $attemptKey,
                (int) \Illuminate\Support\Facades\Cache::get($attemptKey, 0) + 1,
                now()->addMinutes(30)
            );
            return response()->json(['error' => 'Incorrect security answer'], 403);
        }

        \Illuminate\Support\Facades\Cache::forget($attemptKey);

        // Store the same hash format used by the login verifier.
        $user->password = Hash::make($request->new_password);
        $user->save();

        $user->refresh();
        if (!Hash::check($request->new_password, $user->password)) {
            return response()->json(['error' => 'Password reset could not be verified'], 500);
        }

        // Force all existing sessions to authenticate with the new password.
        $user->tokens()->delete();
        RefreshToken::revokeAllForUser($user);

        // Record and flag the reset — the owner may not have done it.
        ActivityLog::create([
            'user_id' => $user->id,
            'action' => 'security',
            'model_type' => 'password_reset',
            'model_id' => $user->id,
            'details' => [
                'event' => 'password_reset',
                'summary' => "Password reset via security question for '{$user->username}'",
                'user_agent' => $request->userAgent(),
            ],
            'ip_address' => $request->ip(),
        ]);
        if ($user->email) {
            $user->notify(new SuspiciousActivityNotification(
                SuspiciousActivityNotification::EVENT_PASSWORD_RESET,
                ['ip' => $request->ip()]
            ));
        }

        return response()->json(['message' => 'Password reset successful'], 200);
    }

    public function securityQuestion(Request $request)
    {
        $request->validate([
            'username' => 'required|string',
        ]);

        $user = User::where('username', $request->username)->first();

        // Uniform response for unknown usernames so this endpoint cannot be
        // used to enumerate accounts; the follow-up answer check will fail anyway.
        return response()->json([
            'security_question' => $user?->security_question ?? 'Registered security question',
        ]);
    }

    public function update(Request $request)
    {
        $user = User::findOrFail(Auth::id());

        if ($request->filled('username') && $request->username !== $user->username) {
            return response()->json(['error' => 'Username cannot be changed'], 422);
        }

        $request->validate([
            'name' => 'sometimes|string|max:255',
            'username' => 'sometimes|string|unique:users,username,' . $user->id,
            'password' => ['nullable', 'string', Password::min(8)->letters()->numbers()->mixedCase(), 'confirmed'],
            'current_password' => 'required_with:password',
            'security_question' => 'nullable|string|max:255',
            'security_answer' => 'nullable|string|max:255',
            'program_type_ids' => 'array',
            'program_type_ids.*' => 'exists:program_types,id',
        ]);

        if ($request->filled('password')) {
            if (!Hash::check($request->current_password, $user->password)) {
                return response()->json(['error' => 'Current password incorrect'], 403);
            }
            $user->password = Hash::make($request->password);
        }

        $user->fill($request->only(['name', 'security_question']));

        if ($request->filled('security_answer')) {
            $user->security_answer = Hash::make($request->security_answer);
        }

        $user->save();

        // Validate program types for update as well
        if ($user->hasRole('teacher') && $request->filled('program_type_ids')) {
            $currentRole = $request->user()->getRoleNames()->first();
            $allowedProgramTypeIds = $this->allowedProgramTypeIdsForAdmin($currentRole);

            foreach ($request->program_type_ids as $ptId) {
                if (!in_array($ptId, $allowedProgramTypeIds)) {
                    return response()->json(['error' => 'You cannot assign this program type'], 403);
                }
            }

            $user->programTypes()->sync($request->program_type_ids);
        }

        return response()->json(['message' => 'Profile updated successfully'], 200);
    }

    public function adminUpdate(Request $request, $id)
    {
        $currentUser = Auth::user();
        $user = User::findOrFail($id);
        $targetRole = $user->getRoleNames()->first();

        // Check if management is allowed based on role hierarchy
        $allowedToManage = $this->allowedToRegister($currentUser->getRoleNames()->first());
        
        if (!in_array($targetRole, $allowedToManage) && !$currentUser->hasRole('super_admin')) {
            return response()->json(['error' => 'You are not allowed to update this role'], 403);
        }

        if ($request->filled('username') && $request->username !== $user->username) {
            return response()->json(['error' => 'Username cannot be changed'], 422);
        }

        // A super admin may not alter another super admin's sign-in or
        // recovery credentials — email included, since it drives password
        // reset delivery. Name and program type edits stay allowed.
        $isSuperAdminPeer = $user->hasRole('super_admin') && $user->id !== $currentUser->id;
        if ($isSuperAdminPeer) {
            $credentialChange = $request->filled('password')
                || $request->filled('security_answer')
                || ($request->filled('security_question') && $request->security_question !== $user->security_question)
                || ($request->has('email') && $request->email !== $user->email);

            if ($credentialChange) {
                return response()->json([
                    'error' => 'You cannot change another super admin\'s credentials or recovery settings.'
                ], 403);
            }
        }

        $request->validate([
            'name' => 'sometimes|string|max:255',
            'username' => 'sometimes|string|unique:users,username,' . $user->id,
            'email' => 'nullable|email|max:255|unique:users,email,' . $user->id,
            'password' => ['nullable', 'string', Password::min(8)->letters()->numbers()->mixedCase(), 'confirmed'],
            'security_question' => 'nullable|string|max:255',
            'security_answer' => 'nullable|string|max:255',
            'program_type_ids' => 'array',
            'program_type_ids.*' => 'exists:program_types,id',
        ]);

        $oldEmail = $user->email;
        $user->fill($request->only(['name', 'username', 'email', 'security_question']));

        $passwordChanged = false;
        if ($request->filled('password')) {
            $user->password = Hash::make($request->password);
            $passwordChanged = true;
        }

        if ($request->filled('security_answer')) {
            $user->security_answer = Hash::make($request->security_answer);
        }

        $user->save();

        // Let the user know an administrator changed their password.
        if ($passwordChanged && $user->email) {
            $user->notify(
                new \App\Notifications\PasswordChangedByAdminNotification(
                    $request->password,
                )
            );
        }

        // Alert the previous mailbox when the account email is swapped —
        // an unnoticed email change is an account-recovery hijack.
        if ($oldEmail && $oldEmail !== $user->email) {
            Notification::route('mail', $oldEmail)
                ->notify(new EmailChangedNotification($user->name, (string) $user->email));
        }

        if ($user->hasRole('teacher') && $request->filled('program_type_ids')) {
            $user->programTypes()->sync($request->program_type_ids);
        }

        return response()->json(['message' => 'User updated successfully'], 200);
    }

    public function destroy(Request $request, $id)
    {
        $currentUser = Auth::user();
        $userToDelete = User::findOrFail($id);
        $targetRole = $userToDelete->getRoleNames()->first();

        // Check if deletion is allowed based on role hierarchy
        $allowedToManage = $this->allowedToRegister($currentUser->getRoleNames()->first());
        
        if (!in_array($targetRole, $allowedToManage) && !$currentUser->hasRole('super_admin')) {
            return response()->json(['error' => 'You are not allowed to delete this role'], 403);
        }

        if ($userToDelete->id === $currentUser->id) {
            return response()->json(['error' => 'You cannot delete your own account.'], 403);
        }

        if ($userToDelete->hasRole('super_admin')) {
            return response()->json(['error' => 'Super admin accounts cannot be deleted.'], 403);
        }

        // Use the service to check if deletion is allowed (extra business logic if any)

        $user = User::findOrFail($id);
        $user->delete();

        return response()->json(['message' => 'User deleted successfully'], 200);
    }

    public function show($id)
    {
        $user = User::with(['roles', 'programTypes'])->findOrFail($id);
        return response()->json($user);
    }

    public function index(Request $request)
    {
        $query = User::with(['roles', 'programTypes']);

        if ($request->filled('role')) {
            $query->whereHas('roles', function($q) use ($request) {
                $q->where('name', $request->role);
            });
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('username', 'like', "%{$search}%");
            });
        }

        $users = $query->latest()->paginate($request->query('per_page', 10));

        // Other super admins' contact/recovery fields are not for peers to see.
        $currentUserId = $request->user()?->id;
        foreach ($users->getCollection() as $u) {
            if ($u->hasRole('super_admin') && $u->id !== $currentUserId) {
                $u->makeHidden(['email', 'security_question']);
            }
        }

        return $users;
    }

    /**
     * Get admin statistics
     */
    public function adminStats(Request $request)
    {
        if (!Auth::check() || !Auth::user()->hasRole('super_admin')) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $stats = AdminManagementService::getAdminStats();
        
        return response()->json([
            'stats' => $stats,
            'message' => 'Admin statistics retrieved successfully'
        ]);
    }
}
