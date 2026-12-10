<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private const DUMMY_PASSWORD_HASH = '$2y$12$1yEEMzKvyqHuYiRxGvNkdO4bxmR/sWOQylpE7QCUQC1I9gcIO3q4C';

    /**
     * Direct Login (Android App Compatible with Dual Roles)
     */
    public function login(Request $request)
    {
        $data = $request->validate([
            'email'     => 'required|email|max:255',
            'password'  => 'required|string|max:255',
            'fcm_token' => 'nullable|string|max:255',
            'role'      => 'nullable|in:admin,employee',
        ]);

        $user = User::where('email', $data['email'])->first();

        $passwordIsValid = Hash::check(
            $data['password'],
            $user ? (string) $user->password : self::DUMMY_PASSWORD_HASH
        );

        if (!$user || !$passwordIsValid) {
            Log::warning('Authentication failed.', [
                'email_hash' => hash('sha256', strtolower($data['email'])),
                'ip' => $request->ip(),
            ]);
            throw ValidationException::withMessages(['email' => 'Invalid email or password.']);
        }

        if ($user->status !== 'active') {
            Log::warning('Deactivated account login attempted.', [
                'user_id' => $user->id,
                'ip' => $request->ip(),
            ]);
            return response()->json([
                'message' => 'Your ID is currently deactivated. Contact your admin.',
            ], 403);
        }

        $roles = array_map('trim', explode(',', $user->role));

        // Agar login ke waqt fcm_token bheja gaya hai toh use update kar dein
        if (!empty($data['fcm_token'])) {
            $user->forceFill(['fcm_token' => $data['fcm_token']])->save();
            DeviceToken::updateOrCreate(
                ['device_token' => $data['fcm_token']],
                ['user_id' => $user->id, 'platform' => 'android', 'last_seen_at' => now()]
            );
        }

        // Roles ko array mein convert karein (e.g., "admin,employee" -> ['admin', 'employee'])
        $isAdmin = count(array_intersect($roles, ['admin', 'super_admin'])) > 0;
        $isEmployee = in_array('employee', $roles);
        $isAdminAccess = $isAdmin || in_array('manager', $roles, true);
        $isDualRole = (bool) $user->is_dual_role;
        $canSwitchProfile = $isDualRole && $isAdminAccess && $isEmployee;

        if (($data['role'] ?? null) === 'admin' && !$isAdminAccess) {
            throw ValidationException::withMessages(['role' => 'You do not have Admin privileges.']);
        }

        if (($data['role'] ?? null) === 'employee' && !$isEmployee) {
            throw ValidationException::withMessages(['role' => 'You do not have Employee privileges.']);
        }

        // Tokens generate karein
        $adminToken = null;
        $employeeToken = null;
        $tokenExpiresAt = now()->addMinutes((int) config('sanctum.expiration', 60));
        $requestedRole = $data['role'] ?? null;

        if ($isAdminAccess && ($canSwitchProfile || $requestedRole === 'admin' || ($requestedRole === null && $isAdminAccess))) {
            $adminAbilities = array_values(array_intersect($roles, ['admin', 'super_admin', 'manager']));
            $adminToken = $user->createToken('android-admin', $adminAbilities, $tokenExpiresAt)->plainTextToken;
        }

        if ($isEmployee && ($canSwitchProfile || $requestedRole === 'employee' || ($requestedRole === null && !$isAdminAccess))) {
            $employeeToken = $user->createToken('android-employee', ['employee'], $tokenExpiresAt)->plainTextToken;
        }

        Log::info('Authentication succeeded.', ['user_id' => $user->id, 'ip' => $request->ip()]);

        $primaryToken = $requestedRole === 'employee'
            ? $employeeToken
            : ($requestedRole === 'admin' ? $adminToken : ($adminToken ?? $employeeToken));
        
        // JSON Response return karein
        return response()->json([
            'message'          => 'Login successful.',
            'token'            => $primaryToken,          // Fallback / Primary token
            'admin_token'      => $adminToken,            // Dual-role admin token
            'employee_token'   => $employeeToken,         // Dual-role employee token
            'token_expires_at' => $tokenExpiresAt->toISOString(),
            'role'             => $user->role,          
            'has_admin_access' => $isAdminAccess,
            'is_dual_role'     => $isDualRole,
            'can_switch_profile' => $canSwitchProfile,
            'user'             => $this->userPayload($user)
        ], 200);
    }

    /**
     * Update FCM Token Endpoint (App baad mein bhi token bhej sakta hai)
     */
    public function updateFcmToken(Request $request)
    {
        $request->validate([
            'fcm_token' => 'required|string|max:255',
        ]);

        $request->user()->forceFill(['fcm_token' => $request->fcm_token])->save();

        DeviceToken::updateOrCreate(
            ['device_token' => $request->fcm_token],
            ['user_id' => $request->user()->id, 'platform' => 'android', 'last_seen_at' => now()]
        );

        return response()->json([
            'message' => 'FCM token updated successfully.'
        ], 200);
    }

    public function logout(Request $request) 
    { 
        $request->user()->currentAccessToken()?->delete(); 
        Log::info('User logged out.', ['user_id' => $request->user()->id]);
        return response()->json(['message' => 'Logged out successfully.'], 200); 
    }

    public function profile(Request $request) 
    { 
        return response()->json(['user' => $this->userPayload($request->user())], 200); 
    }

    private function userPayload(User $u): array 
    { 
        $department = $u->department;

        return [
            'id'           => $u->id,
            'name'         => $u->name,
            'email'        => $u->email,
            'role'         => $u->role,          
            'phone'        => $u->phone ?? null,
            'designation'  => $u->designation ?? null,
            'department_id'=> $u->department_id,
            'department'   => $department instanceof Department
                ? $department->name
                : (is_string($department) ? $department : null),
            'branch'       => $u->branch ?? null,
            'status'       => $u->status ?? 'active',
            'is_dual_role' => (bool) $u->is_dual_role
        ]; 
    }
}