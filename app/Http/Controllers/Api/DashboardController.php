<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\Department;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Sanctum\PersonalAccessToken;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $base = Task::query();
        $this->applyVisibilityScope($base, $user);

        $stats = [
            'total' => (clone $base)->count(),
            'pending' => (clone $base)->where('status', 'Pending')->count(),
            'in_progress' => (clone $base)->where('status', 'In Progress')->count(),
            'completed' => (clone $base)->where('status', 'Completed')->count(),
            'overdue' => (clone $base)->where('status', '!=', 'Completed')
                ->whereNotNull('due_date')->whereDate('due_date', '<', today())->count(),
        ];

        $departmentTaskCounts = Task::query()
            ->select('department_id')
            ->selectRaw('COUNT(*) as task_count')
            ->whereNotNull('department_id');
        $this->applyVisibilityScope($departmentTaskCounts, $user);
        $departmentTaskCounts = $departmentTaskCounts
            ->groupBy('department_id')
            ->pluck('task_count', 'department_id');

        $byDept = Department::where('is_active', true)->get()->map(function ($department) use ($departmentTaskCounts) {
            return [
                'department_id' => $department->id,
                'department' => $department->name,
                'count' => (int) ($departmentTaskCounts[$department->id] ?? 0),
            ];
        });

        $discussions = TaskComment::with(['user:id,name,department_id', 'user.department:id,name', 'task:id,title,department_id'])
            ->whereHas('task', fn (Builder $query) => $this->applyVisibilityScope($query, $user))
            ->latest()
            ->limit(10)
            ->get()
            ->map(fn ($comment) => [
                'id' => $comment->id,
                'user' => $comment->user?->name,
                'department' => $comment->user?->department?->name,
                'task' => $comment->task?->title,
                'comment' => $comment->message,
                'created_at' => $comment->created_at?->toISOString(),
            ]);

        $workforce = User::where('status', 'active');
        if ($this->hasSuperAdminRole($user)) {
            // Super admins can see the complete organization.
        } elseif ($this->hasAdminRole($user)) {
            $workforce->where(function (Builder $query) use ($user) {
                $query->where('parent_id', $user->id)
                    ->orWhereHas('teamAdmins', fn (Builder $admins) => $admins->whereKey($user->id));
            });
        } else {
            $workforce->whereIn('id', $this->visibleUserIds($user));
        }

        return response()->json([
            'stats' => $stats,
            'tasks_by_department' => $byDept,
            'employee_discussions' => $discussions,
            'active_workforce' => $workforce->count(),
        ]);
    }

    private function applyVisibilityScope(Builder $query, User $user): void
    {
        if ($this->hasSuperAdminRole($user)) {
            return;
        }

        if ($this->hasAdminRole($user)) {
            $query->where('created_by', $user->id);
            return;
        }

        $userIds = $this->visibleUserIds($user);
        $query->where(function (Builder $query) use ($userIds) {
            $query->whereIn('created_by', $userIds)
                ->orWhereIn('assigned_to', $userIds);
        });
    }

    private function visibleUserIds(User $user): array
    {
        if ($this->hasUserRole($user, 'manager')) {
            return $user->children()->pluck('id')->push($user->id)->all();
        }

        return [$user->id];
    }

    private function hasAdminRole(User $user): bool
    {
        $roles = array_map('trim', explode(',', (string) $user->role));
        foreach (['admin', 'super_admin'] as $role) {
            if (in_array($role, $roles, true) && $this->tokenAllowsRole($user, $role)) {
                return true;
            }
        }

        return false;
    }

    private function hasSuperAdminRole(User $user): bool
    {
        return $this->hasUserRole($user, 'super_admin');
    }

    private function hasUserRole(User $user, string $role): bool
    {
        return in_array($role, array_map('trim', explode(',', (string) $user->role)), true)
            && $this->tokenAllowsRole($user, $role);
    }

    private function tokenAllowsRole(User $user, string $role): bool
    {
        $token = $user->currentAccessToken();
        return !($token instanceof PersonalAccessToken) || $token->can($role);
    }
}
