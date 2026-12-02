<?php

namespace App\Http\Controllers\Api;

use App\Models\AppNotification;
use App\Models\Task;
use App\Jobs\SendFcmPushNotification;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Message;
use Laravel\Sanctum\PersonalAccessToken;

class ChatController extends Controller
{
    public function index(Request $request, Task $task)
    {
        $this->authorizeParticipant($request, $task);

        $messages = Message::with('user:id,name')
            ->where('task_id', $task->id)
            ->orderBy('created_at', 'asc')
            ->paginate(50);

        return response()->json([
            'status' => true,
            'data' => $messages->items(),
            'meta' => [
                'current_page' => $messages->currentPage(),
                'last_page' => $messages->lastPage(),
                'per_page' => $messages->perPage(),
                'total' => $messages->total(),
            ],
        ]);
    }

    public function store(Request $request, Task $task)
    {
        $this->authorizeParticipant($request, $task);
        $request->merge([
            'message' => $request->input('message')
                ?? $request->input('comment')
                ?? $request->input('body')
                ?? $request->input('text'),
        ]);
        $data = $request->validate([
            'message' => 'required|string|max:5000',
        ]);

        $message = Message::create([
            'task_id' => $task->id,
            'user_id' => $request->user()->id,
            'message' => trim($data['message']),
        ])->load('user:id,name');

        $otherParticipantId = $request->user()->id === $task->assigned_to
            ? $task->created_by
            : $task->assigned_to;

        if ($otherParticipantId && $otherParticipantId !== $request->user()->id) {
            $title = 'New task discussion message';
            $body = $request->user()->name . ' sent a message about "' . $task->title . '".';

            AppNotification::create([
                'user_id' => $otherParticipantId,
                'task_id' => $task->id,
                'title' => $title,
                'message' => $body,
                'type' => 'task_message',
            ]);

            SendFcmPushNotification::dispatch($otherParticipantId, $title, $body, [
                'task_id' => (string) $task->id,
                'type' => 'task_message',
            ]);
        }

        return response()->json([
            'status' => true,
            'data' => $message,
        ], 201);
    }

    private function authorizeParticipant(Request $request, Task $task): void
    {
        $user = $request->user();
        $isSuperAdmin = $this->hasRole($user, 'super_admin');
        $hasAdminAccess = $this->hasRole($user, 'admin');
        $isManager = $this->hasRole($user, 'manager');
        $isAdminCreatedTask = $hasAdminAccess && $task->created_by === $user->id;
        $isTaskParticipant = $task->assigned_to === $user->id
            || ($isManager && $task->created_by === $user->id);
        $isSubordinateTask = $isManager && (
            $user->children()->whereKey($task->created_by)->exists()
            || $user->children()->whereKey($task->assigned_to)->exists()
        );

        abort_unless(
            $isSuperAdmin || $isAdminCreatedTask || $isTaskParticipant || $isSubordinateTask,
            403,
            'You are not a participant in this task.'
        );
    }

    private function hasRole(\App\Models\User $user, string $role): bool
    {
        $token = $user->currentAccessToken();
        return in_array($role, array_map('trim', explode(',', (string) $user->role)), true)
            && (!($token instanceof PersonalAccessToken) || $token->can($role));
    }
}