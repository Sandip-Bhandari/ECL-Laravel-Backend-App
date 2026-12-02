<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\User;
use App\Services\FcmPushService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class TaskController extends Controller
{
   public function index(Request $request)
    {
        $user = $request->user();
        
        $q = Task::with(['department', 'assignee', 'creator', 'comments.user', 'attachments'])
            ->latest();

        // Admins see all tasks; managers and employees are scoped to their users.
        if (!$this->hasAdminRole($user)) {
            $this->applyUserTaskScope($q, $user);
        }

        if ($request->filled('status')) {
            $q->where('status', $request->status);
        }
        
        if ($request->filled('department_id')) {
            $q->where('department_id', $request->integer('department_id'));
        }
        
        if ($request->filled('assigned_to')) {
            $q->where('assigned_to', $request->integer('assigned_to'));
        }
        
        // Filter for created_by (Includes both created and assigned tasks for that user)
        if ($request->filled('created_by')) {
            $userId = $request->integer('created_by');
            $q->where(function($query) use ($userId) {
                $query->where('created_by', $userId)
                      ->orWhere('assigned_to', $userId);
            });
        }

        return response()->json($q->get()->map(fn($t) => $this->payload($t)));
    }

    public function getEmployeeTasks(Request $request)
    {
        $user = $request->user();
        
        $tasks = Task::with(['department', 'assignee', 'creator', 'comments.user', 'attachments'])
            ->where('assigned_to', $user->id)
            ->latest()
            ->get();

        return response()->json($tasks->map(fn($t) => $this->payload($t)));
    }

    public function show(Request $request, Task $task) 
    { 
        $this->authorizeView($request->user(), $task); 
        return response()->json($this->payload($task->load(['department', 'assignee', 'creator', 'comments.user', 'attachments']))); 
    }

    public function downloadAttachment(Request $request, Task $task, TaskAttachment $attachment)
    {
        abort_unless($attachment->task_id === $task->id, 404);
        $this->authorizeView($request->user(), $task);

        abort_unless(Storage::disk('local')->exists($attachment->file_path), 404);

        return Storage::disk('local')->download(
            $attachment->file_path,
            $attachment->file_name,
            ['X-Content-Type-Options' => 'nosniff']
        );
    }

    public function store(Request $request)
    {
        try {
            $currentUser = $request->user(); 

            // 1. Department Name to ID conversion with safety
            if ($request->has('department') && !$request->has('department_id')) {
                $deptName = $request->input('department');
                $dept = \App\Models\Department::where('name', 'like', '%' . $deptName . '%')->first();
                if ($dept) {
                    $request->merge(['department_id' => $dept->id]);
                } else {
                    return response()->json([
                        'message' => "Department '{$deptName}' database mein nahi mila."
                    ], 422);
                }
            }

            // 2. Employee Name to ID conversion with safety
            if ($request->has('assigned_to') && !is_numeric($request->input('assigned_to'))) {
                $empName = $request->input('assigned_to');
                $employee = \App\Models\User::where('name', 'like', '%' . $empName . '%')->first();
                if ($employee) {
                    $request->merge(['assigned_to' => $employee->id]);
                } else {
                    return response()->json([
                        'message' => "Employee '{$empName}' database mein nahi mila. Kripya sahi naam chunein."
                    ], 422);
                }
            }

            $data = $request->validate([
                'title' => 'required|string|max:255',
                'description' => 'nullable|string',
                'department_id' => 'nullable|exists:departments,id',
                'assigned_to' => 'nullable|exists:users,id',
                'priority' => ['required', Rule::in(['High', 'Medium', 'Low'])],
                'status' => ['nullable', Rule::in(['Pending', 'In Progress', 'Approval for Completed', 'Completed'])],
                'due_date' => 'nullable|date',
                'attachment' => 'nullable|file|max:10240|mimes:pdf,png,jpg,jpeg,doc,docx,xls,xlsx'
            ]);

            if (isset($data['assigned_to']) && !$this->hasAdminRole($currentUser)) {
                if (!$this->canManageTaskUser($currentUser, (int) $data['assigned_to'])) {
                    return response()->json([
                        'message' => 'Unauthorized: You can only assign tasks to yourself or your direct reporting subordinates.'
                    ], 403);
                }
            }
            if (isset($data['assigned_to']) && User::whereKey($data['assigned_to'])->where('status', 'active')->doesntExist()) {
                return response()->json(['message' => 'Tasks can only be assigned to active users.'], 422);
            }

            $attachment = $request->file('attachment'); 
            unset($data['attachment']);

            $data['created_by'] = $currentUser->id; 
            $data['status'] = $data['status'] ?? 'Pending';

            $task = DB::transaction(function() use ($data, $attachment, $request, $currentUser) {
                $newTask = Task::create($data); 
                
                if ($attachment) {
                    $this->saveAttachment($newTask, $attachment, $currentUser->id);
                } 
                
                $recipients = $this->notificationRecipients(
                    [$newTask->assigned_to],
                    $currentUser->id
                );
                if ($recipients) {
                    $this->notifyTaskUsers(
                        $recipients,
                        $newTask->id,
                        'New Task Assigned',
                        'You have been assigned: ' . $newTask->title,
                        'task_assigned',
                        [
                            'status' => (string) $newTask->status,
                            'due_date' => $newTask->due_date ? $newTask->due_date->format('Y-m-d') : '',
                        ]
                    );
                }

                return $newTask;
            });

            return response()->json([
                'message' => 'Task created and assigned successfully.',
                'task' => $this->payload($task->load(['department', 'assignee', 'creator', 'attachments']))
            ], 201);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'message' => 'Validation Error',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Task operation failed.', [
                'exception' => $e,
                'user_id' => $request->user()?->id,
            ]);
            return response()->json([
                'message' => 'Unable to complete the task operation.'
            ], 500);
        }
    }

    public function update(Request $request, Task $task)
    {
        $currentUser = $request->user();
        $roles = array_map('trim', explode(',', (string) $currentUser->role));
        $hasAdminRole = $this->hasAdminRole($currentUser) || in_array('manager', $roles, true);

        if (!$this->hasAdminRole($currentUser)) {
            $this->authorizeView($currentUser, $task);
        }

        $data = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
            'department_id' => 'nullable|exists:departments,id',
            'assigned_to' => 'nullable|exists:users,id',
            'priority' => ['sometimes', Rule::in(['High', 'Medium', 'Low'])],
            'status' => [Rule::in(['Pending', 'In Progress', 'Approval for Completed', 'Completed'])],
            'due_date' => 'nullable|date_format:Y-m-d',
            'attachment' => 'nullable|file|max:10240|mimes:pdf,png,jpg,jpeg,doc,docx,xls,xlsx'
        ]);

        if (isset($data['assigned_to']) && !$this->hasAdminRole($currentUser)
            && !$this->canManageTaskUser($currentUser, (int) $data['assigned_to'])) {
            return response()->json([
                'message' => 'Unauthorized: You can only assign tasks to yourself or your direct reporting subordinates.'
            ], 403);
        }
        if (isset($data['assigned_to']) && User::whereKey($data['assigned_to'])->where('status', 'active')->doesntExist()) {
            return response()->json(['message' => 'Tasks can only be assigned to active users.'], 422);
        }

        if (array_key_exists('status', $data)) {
            $isAssignee = $task->assigned_to === $currentUser->id;
            $isCreator = $task->created_by === $currentUser->id;
            $assigneeCanUpdate = $isAssignee
                && in_array($data['status'], ['Pending', 'In Progress', 'Approval for Completed'], true);
            $creatorCanApprove = $isCreator
                && $hasAdminRole
                && $task->status === 'Approval for Completed'
                && $data['status'] === 'Completed';

            abort_unless(
                $assigneeCanUpdate || $creatorCanApprove,
                403,
                'Only the task assignee can update progress, and only the task creator can approve completion.'
            );
        }

        $attachment = $request->file('attachment'); 
        unset($data['attachment']);

        if (array_key_exists('status', $data)) {
            $data['completed_at'] = $data['status'] === 'Completed' ? ($task->completed_at ?? now()) : null;
        }

        $actorId = $currentUser->id;
        $oldAssignee = $task->assigned_to;
        $oldStatus = $task->status;
        $originalValues = $task->getRawOriginal();
        $assignmentChanged = array_key_exists('assigned_to', $data)
            && (int) ($data['assigned_to'] ?? 0) !== (int) ($oldAssignee ?? 0);
        $statusChanged = array_key_exists('status', $data)
            && $data['status'] !== $oldStatus;
        $detailsChanged = $attachment !== null;
        foreach (['title', 'description', 'department_id', 'priority', 'due_date'] as $field) {
            if (array_key_exists($field, $data) && ($originalValues[$field] ?? null) != $data[$field]) {
                $detailsChanged = true;
                break;
            }
        }

        DB::transaction(function() use (
            $task,
            $data,
            $attachment,
            $request,
            $actorId,
            $oldAssignee,
            $assignmentChanged,
            $statusChanged,
            $detailsChanged
        ) {
            $task->update($data); 
            
            if ($attachment) {
                $this->saveAttachment($task, $attachment, $request->user()->id);
            } 
            
            if ($assignmentChanged) {
                $newAssigneeRecipients = $this->notificationRecipients(
                    [$task->assigned_to],
                    $actorId
                );
                if ($newAssigneeRecipients) {
                    $this->notifyTaskUsers(
                        $newAssigneeRecipients,
                        $task->id,
                        'New Task Assigned',
                        'You have been assigned: ' . $task->title,
                        'task_assigned',
                        ['status' => (string) $task->status]
                    );
                }

                $previousParticipants = $this->notificationRecipients(
                    [$task->created_by, $oldAssignee],
                    $actorId
                );
                if ($previousParticipants) {
                    $this->notifyTaskUsers(
                        $previousParticipants,
                        $task->id,
                        'Task Assignment Updated',
                        'The assignment changed for "' . $task->title . '".',
                        'task_assignment_updated',
                        ['status' => (string) $task->status]
                    );
                }
            }

            $changes = [];
            if ($statusChanged) {
                $changes[] = 'Status changed to ' . $task->status;
            }
            if ($detailsChanged) {
                $changes[] = 'Task details were updated';
            }
            $recipients = $this->notificationRecipients(
                [$task->created_by, $task->assigned_to],
                $actorId
            );
            if ($changes && $recipients) {
                $this->notifyTaskUsers(
                    $recipients,
                    $task->id,
                    'Task Updated',
                    implode('. ', $changes) . ' for "' . $task->title . '".',
                    $statusChanged ? 'task_status' : 'task_updated',
                    ['status' => (string) $task->status]
                );
            }
        });

        return response()->json([
            'message' => 'Task updated.',
            'task' => $this->payload($task->fresh(['department', 'assignee', 'creator', 'comments.user', 'attachments']))
        ]);
    }

    public function updateMyTask(Request $request, Task $task)
    {
        abort_unless($task->assigned_to === $request->user()->id, 403, 'This task is not assigned to you.');
        
        $data = $request->validate([
            'status' => [Rule::in(['Pending', 'In Progress', 'Approval for Completed'])]
        ]);
        
        $data['completed_at'] = null;
        $oldStatus = $task->status;
        DB::transaction(function() use ($task, $data, $request, $oldStatus) {
            $task->update($data);

            if ($task->status !== $oldStatus) {
                $recipients = $this->notificationRecipients(
                    [$task->created_by],
                    $request->user()->id
                );
                if ($recipients) {
                    $title = $task->status === 'Approval for Completed'
                        ? 'Task Completion Requested'
                        : 'Task Status Updated';
                    $this->notifyTaskUsers(
                        $recipients,
                        $task->id,
                        $title,
                        $request->user()->name . ' changed "' . $task->title . '" to ' . $task->status . '.',
                        'task_status',
                        ['status' => (string) $task->status]
                    );
                }
            }
        });

        return response()->json([
            'message' => $task->status === 'Approval for Completed'
                ? 'Task completion approval requested.'
                : 'Task status updated.',
            'task' => $this->payload($task->fresh(['department', 'assignee']))
        ]);
    }

    public function destroy(Request $request, Task $task) 
    { 
        $currentUser = $request->user();
        $roles = array_map('trim', explode(',', (string) $currentUser->role));
        $isManager = in_array('manager', $roles, true);

        if ($isManager) {
            $this->authorizeView($currentUser, $task);
        } elseif (!$this->hasAdminRole($currentUser) && $task->created_by !== $currentUser->id) {
            return response()->json(['message' => 'Unauthorized to delete this task.'], 403);
        }

        DB::transaction(function() use ($task, $currentUser) {
            $recipients = $this->notificationRecipients(
                [$task->created_by, $task->assigned_to],
                $currentUser->id
            );
            if ($recipients) {
                $this->notifyTaskUsers(
                    $recipients,
                    null,
                    'Task Deleted',
                    'Task "' . $task->title . '" was deleted.',
                    'task_deleted'
                );
            }

            $task->delete();
        });
        return response()->json(['message' => 'Task deleted.']); 
    }

    private function notificationRecipients(array $userIds, int $actorId): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', $userIds),
            fn (int $userId) => $userId > 0 && $userId !== $actorId
        )));
    }

    private function notifyTaskUsers(
        array $userIds,
        ?int $taskId,
        string $title,
        string $message,
        string $type,
        array $data = []
    ): void {
        foreach ($userIds as $userId) {
            AppNotification::create([
                'user_id' => $userId,
                'task_id' => $taskId,
                'title' => $title,
                'message' => $message,
                'type' => $type,
            ]);

            $pushData = $data;
            if ($taskId !== null) {
                $pushData['task_id'] = (string) $taskId;
            }
            $pushData['type'] = $type;

            DB::afterCommit(static function () use ($userId, $title, $message, $pushData): void {
                app(FcmPushService::class)->sendToUser($userId, $title, $message, $pushData);
            });
        }
    }

    private function saveAttachment(Task $task, $file, $userId): void 
    { 
        $path = $file->store('tasks/' . $task->id, 'local');
        TaskAttachment::create([
            'task_id' => $task->id,
            'uploaded_by' => $userId,
            'file_name' => $file->getClientOriginalName(),
            'file_path' => $path,
            'mime_type' => $file->getMimeType(),
            'file_size' => $file->getSize()
        ]); 
    }

    private function authorizeView(User $user, Task $task): void 
    { 
        $roles = array_map('trim', explode(',', (string) $user->role));
        $isManager = in_array('manager', $roles, true);
        $isTaskParticipant = $task->assigned_to === $user->id
            || ($isManager && $task->created_by === $user->id);
        $isSubordinateTask = $isManager && (
            $user->children()->whereKey($task->created_by)->exists()
            || $user->children()->whereKey($task->assigned_to)->exists()
        );

        abort_unless(
            $this->hasAdminRole($user) || $isTaskParticipant || $isSubordinateTask,
            403,
            'You are not a participant in this task.'
        );
    }

    private function applyUserTaskScope(Builder $query, User $user): void
    {
        $roles = array_map('trim', explode(',', (string) $user->role));
        if (!in_array('manager', $roles, true)) {
            $query->where('assigned_to', $user->id);
            return;
        }

        $userIds = $user->children()->pluck('id')->push($user->id)->all();
        $query->where(function (Builder $query) use ($userIds) {
            $query->whereIn('created_by', $userIds)
                ->orWhereIn('assigned_to', $userIds);
        });
    }

    private function canManageTaskUser(User $user, int $userId): bool
    {
        return $user->id === $userId || $user->children()->whereKey($userId)->exists();
    }

    private function hasAdminRole(User $user): bool
    {
        $roles = array_map('trim', explode(',', (string) $user->role));
        return count(array_intersect($roles, ['admin', 'super_admin'])) > 0;
    }

    private function payload(Task $t): array 
    { 
        return [
            'id' => $t->id,
            'title' => $t->title,
            'description' => $t->description,
            'status' => $t->status,
            'priority' => $t->priority ?? 'Medium',
            'due_date' => $t->due_date?->format('Y-m-d'),
            'is_overdue' => $t->is_overdue,
            'department_id' => $t->department_id,
            'department' => $t->department?->name,
            'assigned_to' => $t->assigned_to,
            'assigned_employee' => $t->assignee?->name,
            'created_by' => $t->created_by,
            'created_by_name' => $t->creator?->name,
            'completed_at' => $t->completed_at?->toISOString(),
            'comments' => $t->relationLoaded('comments') ? $t->comments->map(fn($c) => [
                'id' => $c->id,
                'task_id' => $c->task_id,
                'user_id' => $c->user_id,
                'user_name' => $c->user?->name,
                'comment' => $c->message,
                'created_at' => $c->created_at?->toISOString()
            ]) : [],
            'attachments' => $t->relationLoaded('attachments') ? $t->attachments->map(fn($a) => [
                'id' => $a->id,
                'file_name' => $a->file_name,
                'mime_type' => $a->mime_type,
                'file_size' => $a->file_size,
                'url' => $a->url
            ]) : []
        ]; 
    }
}