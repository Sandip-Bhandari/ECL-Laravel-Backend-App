<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class EmployeeController extends Controller
{
    public function index(Request $request)
    {
        $currentUser = auth()->user();
        $q = User::orderBy('name');

        if ($this->hasRole($currentUser, 'super_admin')) {
            // Super admin can view the complete organization.
        } elseif ($this->hasRole($currentUser, 'admin')) {
            $q->where(function ($query) use ($currentUser) {
                $query->where('parent_id', $currentUser->id)
                    ->orWhereHas('teamAdmins', fn ($admins) => $admins->whereKey($currentUser->id));
            });
        } elseif ($this->hasRole($currentUser, 'manager')) {
            $q->where('parent_id', $currentUser->id);
        } else {
            $q->where('id', $currentUser->id);
        }

        if ($request->filled('search')) {
            $q->where(fn($x) => $x->where('name', 'like', '%' . $request->search . '%')->orWhere('email', 'like', '%' . $request->search . '%'));
        }
        if ($request->filled('department_id')) {
            $q->where('department_id', $request->integer('department_id'));
        } elseif ($request->filled('department')) {
            $q->whereHas('department', fn ($department) => $department->where('name', $request->input('department')));
        }
        if ($request->filled('role')) {
            $q->where('role', $request->role);
        }
        if ($request->filled('status')) {
            $q->where('status', $request->status);
        }

        return response()->json($q->get()->map(fn($u) => $this->payload($u)));
    }

    public function available(Request $request)
    {
        $currentUser = $request->user();
        if (!$this->hasRole($currentUser, 'admin') && !$this->hasRole($currentUser, 'super_admin')) {
            return response()->json(['message' => 'Only administrators can add existing employees.'], 403);
        }

        $query = User::query()
            ->where('status', 'active')
            ->whereIn('role', ['employee', 'admin,employee'])
            ->whereKeyNot($currentUser->id)
            ->where(function ($users) use ($currentUser) {
                $users->whereNull('parent_id')
                    ->orWhere('parent_id', '!=', $currentUser->id);
            })
            ->whereDoesntHave('teamAdmins', fn ($admins) => $admins->whereKey($currentUser->id))
            ->orderBy('name');

        if ($request->filled('search')) {
            $search = $request->string('search')->toString();
            $query->where(fn ($users) => $users
                ->where('name', 'like', '%' . $search . '%')
                ->orWhere('email', 'like', '%' . $search . '%'));
        }

        return response()->json($query->get()->map(fn (User $user) => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'designation' => $user->designation,
            'department' => $this->departmentName($user),
        ]));
    }

    public function attach(Request $request, User $employee)
    {
        $currentUser = $request->user();
        if (!$this->hasRole($currentUser, 'admin') && !$this->hasRole($currentUser, 'super_admin')) {
            return response()->json(['message' => 'Only administrators can add existing employees.'], 403);
        }

        if (
            $employee->id === $currentUser->id
            || !in_array($employee->role, ['employee', 'admin,employee'], true)
            || $employee->status !== 'active'
        ) {
            return response()->json(['message' => 'Select an active employee account.'], 422);
        }

        if ($employee->parent_id === $currentUser->id) {
            return response()->json(['message' => 'This employee is already in your team.'], 409);
        }

        $currentUser->teamMembers()->syncWithoutDetaching([$employee->id]);

        return response()->json([
            'message' => 'Existing employee added to your team.',
            'user' => $this->payload($employee),
        ], 200);
    }

    public function show(Request $request, User $employee)
    {
        if (!$this->canManageUser($request->user(), $employee)) {
            return response()->json(['message' => 'You are not authorized to view this profile.'], 403);
        }

        return response()->json(['user' => $this->payload($employee)]);
    }

    public function store(Request $request)
    {
        try {
            $data = $request->validate([
                'name' => 'required|string|max:255',
                'email' => 'required|email|max:255|unique:users,email',
                'password' => 'required|string|min:12|max:255',
                'phone' => 'nullable|string|max:30',
                'designation' => 'nullable|string|max:255',
                'department_id' => 'nullable|integer|exists:departments,id',
                'branch' => 'nullable|string|max:255',
                'role' => ['required', Rule::in(['super_admin', 'admin', 'manager', 'employee', 'admin,employee'])],
                'is_dual_role' => 'nullable|boolean',
                'parent_id' => 'nullable|integer|exists:users,id',
            ]);

            $data['password'] = Hash::make($data['password']);
            
            $data['status'] = 'active';
            $currentUser = $request->user();
            $allowedRoles = $this->creatableRoles($currentUser);
            if (!in_array($data['role'], $allowedRoles, true)) {
                return response()->json([
                    'message' => 'You are not authorized to create this role.'
                ], 403);
            }

            // Agar role 'admin,employee' hai toh automatic is_dual_role true set ho jayega
            if (isset($data['role']) && $data['role'] === 'admin,employee') {
                $data['is_dual_role'] = true;
            } else {
                $data['is_dual_role'] = $request->input('is_dual_role', false);
            }

            $data['parent_id'] = $this->hasRole($currentUser, 'super_admin')
                ? ($data['parent_id'] ?? null)
                : $currentUser->id;

            $u = new User();
            $u->fill(Arr::only($data, [
                'name', 'email', 'password', 'phone', 'designation', 'department_id', 'branch',
            ]));
            $u->forceFill(Arr::only($data, [
                'role', 'status', 'is_dual_role', 'parent_id',
            ]))->save();
            Log::info('Staff account created.', [
                'actor_id' => $currentUser->id,
                'user_id' => $u->id,
                'parent_id' => $data['parent_id'],
            ]);

            return response()->json([
                'message' => 'Staff profile created successfully under your chain.', 
                'user' => $this->payload($u)
            ], 201);

        } catch (\Illuminate\Validation\ValidationException $e) {
            Log::error('Validation Error:', $e->errors());
            return response()->json(['message' => 'Validation failed', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            Log::error('Database Error:', ['error' => $e->getMessage()]);
            return response()->json(['message' => 'Unable to create staff profile.'], 500);
        }
    }

    public function update(Request $request, User $employee)
    {
        $currentUser = auth()->user();
        if (!$this->canManageUser($currentUser, $employee)) {
            return response()->json(['message' => 'Unauthorized: You can only modify your direct subordinates.'], 403);
        }

        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($employee->id)],
            'password' => 'sometimes|required|string|min:12|max:255',
            'current_password' => 'sometimes|required|string|max:255',
            'phone' => 'nullable|string|max:30',
            'designation' => 'nullable|string|max:255',
            'department_id' => 'nullable|integer|exists:departments,id',
            'branch' => 'nullable|string|max:255',
            'role' => ['sometimes', Rule::in(['super_admin', 'admin', 'manager', 'employee', 'admin,employee'])],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            'is_dual_role' => 'nullable|boolean'
        ]);

        if (isset($data['role']) && !in_array($data['role'], $this->creatableRoles($currentUser), true)) {
            return response()->json(['message' => 'You are not authorized to assign this role.'], 403);
        }

        if ($employee->id === $currentUser->id && ($data['status'] ?? null) === 'inactive') {
            return response()->json(['message' => 'You cannot deactivate your own account.'], 422);
        }

        $credentialChange = array_key_exists('email', $data) || array_key_exists('password', $data);
        $currentPassword = $data['current_password'] ?? null;
        unset($data['current_password']);
        if ($credentialChange && (!is_string($currentPassword) || !Hash::check($currentPassword, $currentUser->password))) {
            return response()->json([
                'message' => 'Current password is required to change login credentials.',
                'errors' => ['current_password' => ['The current password is incorrect.']],
            ], 422);
        }

        if (isset($data['role']) && $data['role'] === 'admin,employee') {
            $data['is_dual_role'] = true;
        }

        if (array_key_exists('password', $data)) { 
            $data['password'] = $data['password'] ? Hash::make($data['password']) : $employee->password; 
        }
        
        $deactivating = ($data['status'] ?? null) === 'inactive'
            && $employee->status !== 'inactive';
        $previousRole = $employee->role;
        $previousStatus = $employee->status;
        $passwordChanging = array_key_exists('password', $data);
        $profileData = Arr::only($data, [
            'name', 'email', 'password', 'phone', 'designation', 'department_id', 'branch',
        ]);
        $privilegedData = Arr::only($data, ['role', 'status', 'is_dual_role']);

        DB::transaction(function () use ($employee, $profileData, $privilegedData, $deactivating, $passwordChanging) {
            $employee->fill($profileData);
            $employee->forceFill($privilegedData)->save();

            if ($deactivating || $passwordChanging) {
                $employee->tokens()->delete();
            }
        });

        $updatedEmployee = $employee->fresh();
        Log::info('Staff account updated.', [
            'actor_id' => $currentUser->id,
            'user_id' => $employee->id,
            'changed_fields' => array_values(array_diff(array_keys($data), ['password'])),
            'previous_role' => $previousRole,
            'role' => $updatedEmployee->role,
            'previous_status' => $previousStatus,
            'status' => $updatedEmployee->status,
            'credential_changed' => $credentialChange,
        ]);

        return response()->json([
            'message' => 'Staff profile updated.', 
            'user' => $this->payload($updatedEmployee)
        ]);
    }

    public function destroy(User $employee) 
    { 
        $currentUser = auth()->user();

        if ($employee->id === $currentUser->id) {
            return response()->json(['message' => 'You cannot delete your own account.'], 422); 
        }

        if (!$this->canManageUser($currentUser, $employee)) {
            return response()->json(['message' => 'Unauthorized: You can only remove your direct subordinates.'], 403);
        }

        if ($this->hasRole($currentUser, 'admin') && !$this->hasRole($currentUser, 'super_admin')) {
            return response()->json(['message' => 'User accounts cannot be deleted. Change the account status instead.'], 403);
        }

        DB::transaction(function () use ($employee) {
            $employee->forceFill(['status' => 'inactive'])->save();
            $employee->tokens()->delete();
        });
        Log::warning('Staff account deactivated.', [
            'actor_id' => $currentUser->id,
            'user_id' => $employee->id,
        ]);

        return response()->json(['message' => 'Staff account deactivated.']);
    }

    private function payload(User $u): array 
    { 
        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'role' => $u->role,
            'phone' => $u->phone ?? null,
            'designation' => $u->designation ?? null,
            'department_id' => $u->department_id,
            'department' => $this->departmentName($u),
            'branch' => $u->branch ?? null,
            'status' => $u->status ?? 'active',
            'parent_id' => $u->parent_id ?? null,
            // App ke liye is_dual_role bhi payload mein bhej diya gaya hai taaki UI par switch button show ho sake
            'is_dual_role' => (bool) ($u->is_dual_role ?? ($u->role === 'admin,employee'))
        ]; 
    }

    private function departmentName(User $user): ?string
    {
        $department = $user->department;

        if ($department instanceof Department) {
            return $department->name;
        }

        return is_string($department) ? $department : null;
    }

    private function hasRole(?User $user, string $role): bool
    {
        if (!$user) {
            return false;
        }

        $roles = array_map('trim', explode(',', (string) $user->role));
        return in_array($role, $roles, true);
    }

    private function creatableRoles(User $currentUser): array
    {
        if ($this->hasRole($currentUser, 'super_admin')) {
            return ['super_admin', 'admin', 'manager', 'employee', 'admin,employee'];
        }

        if ($this->hasRole($currentUser, 'admin')) {
            return ['admin', 'employee', 'admin,employee'];
        }

        if ($this->hasRole($currentUser, 'manager')) {
            return ['employee'];
        }

        return [];
    }

    private function canManageUser(User $currentUser, User $employee): bool
    {
        if ($this->hasRole($currentUser, 'super_admin')) {
            return true;
        }

        if ($this->hasRole($currentUser, 'admin')) {
            return $employee->parent_id === $currentUser->id
                || $employee->teamAdmins()->whereKey($currentUser->id)->exists()
                || $employee->id === $currentUser->id;
        }

        return $this->hasRole($currentUser, 'manager')
            && $employee->parent_id === $currentUser->id;
    }
}