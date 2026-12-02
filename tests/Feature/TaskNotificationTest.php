<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\Task;
use App\Models\User;
use App\Services\FcmPushService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TaskNotificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_task_creation_notifies_the_assignee(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', $manager->id);
        $push = $this->fakePush();

        $response = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/admin/tasks', [
                'title' => 'Assigned task',
                'assigned_to' => $employee->id,
                'priority' => 'Medium',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('notifications', [
            'user_id' => $employee->id,
            'title' => 'New Task Assigned',
            'type' => 'task_assigned',
        ]);
        $this->assertPush(
            $push,
            $employee->id,
            'New Task Assigned',
            'You have been assigned: Assigned task',
            'task_assigned',
            $response->json('task.id'),
            status: 'Pending'
        );
    }

    public function test_task_detail_edits_notify_the_other_participant(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', $manager->id);
        $task = $this->createTask($manager, $employee);
        $push = $this->fakePush();

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/admin/tasks/{$task->id}", ['priority' => 'High'])
            ->assertOk();

        $this->assertDatabaseHas('notifications', [
            'user_id' => $employee->id,
            'task_id' => $task->id,
            'type' => 'task_updated',
        ]);
        $this->assertPush(
            $push,
            $employee->id,
            'Task Updated',
            'Task details were updated for "Sample task".',
            'task_updated',
            $task->id
        );
    }

    public function test_reassignment_notifies_new_and_previous_assignees(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $previousAssignee = $this->createUser('previous@example.test', 'employee', $manager->id);
        $newAssignee = $this->createUser('new@example.test', 'employee', $manager->id);
        $task = $this->createTask($manager, $previousAssignee);
        $push = $this->fakePush();

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/admin/tasks/{$task->id}", ['assigned_to' => $newAssignee->id])
            ->assertOk();

        $this->assertDatabaseHas('notifications', [
            'user_id' => $newAssignee->id,
            'task_id' => $task->id,
            'type' => 'task_assigned',
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $previousAssignee->id,
            'task_id' => $task->id,
            'type' => 'task_assignment_updated',
        ]);
        $this->assertPush(
            $push,
            $newAssignee->id,
            'New Task Assigned',
            'You have been assigned: Sample task',
            'task_assigned',
            $task->id
        );
        $this->assertPush(
            $push,
            $previousAssignee->id,
            'Task Assignment Updated',
            'The assignment changed for "Sample task".',
            'task_assignment_updated',
            $task->id
        );
    }

    public function test_status_changes_notify_the_other_participant(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', $manager->id);
        $task = $this->createTask($manager, $employee, 'In Progress');
        $push = $this->fakePush();

        $this->actingAs($employee, 'sanctum')
            ->putJson("/api/employee/tasks/{$task->id}", [
                'status' => 'Approval for Completed',
            ])
            ->assertOk();

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/admin/tasks/{$task->id}", ['status' => 'Completed'])
            ->assertOk();

        $this->assertDatabaseHas('notifications', [
            'user_id' => $manager->id,
            'task_id' => $task->id,
            'title' => 'Task Completion Requested',
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $employee->id,
            'task_id' => $task->id,
            'type' => 'task_status',
        ]);
        $this->assertPush(
            $push,
            $manager->id,
            'Task Completion Requested',
            'Employee changed "Sample task" to Approval for Completed.',
            'task_status',
            $task->id,
            'Approval for Completed'
        );
        $this->assertPush(
            $push,
            $employee->id,
            'Task Updated',
            'Status changed to Completed for "Sample task".',
            'task_status',
            $task->id,
            'Completed'
        );
    }

    public function test_only_task_creator_can_approve_completion(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', $manager->id);
        $unrelatedAdmin = $this->createUser('admin@example.test', 'admin');
        $task = $this->createTask($manager, $employee, 'Approval ownership task', 'In Progress');
        $this->fakePush();

        $this->actingAs($employee, 'sanctum')
            ->putJson("/api/employee/tasks/{$task->id}", [
                'status' => 'Approval for Completed',
            ])
            ->assertOk();

        $this->actingAs($unrelatedAdmin, 'sanctum')
            ->putJson("/api/admin/tasks/{$task->id}", ['status' => 'Completed'])
            ->assertForbidden();

        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => 'Approval for Completed',
        ]);

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/admin/tasks/{$task->id}", ['status' => 'Completed'])
            ->assertOk();

        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => 'Completed',
        ]);
    }

    public function test_task_deletion_notifies_participants_without_a_dead_task_link(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', $manager->id);
        $task = $this->createTask($manager, $employee);
        $push = $this->fakePush();

        $this->actingAs($manager, 'sanctum')
            ->deleteJson("/api/admin/tasks/{$task->id}")
            ->assertOk();

        $this->assertDatabaseMissing('tasks', ['id' => $task->id]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $employee->id,
            'task_id' => null,
            'type' => 'task_deleted',
        ]);
        $this->assertPush(
            $push,
            $employee->id,
            'Task Deleted',
            'Task "Sample task" was deleted.',
            'task_deleted'
        );
    }

    public function test_chat_messages_notify_the_other_task_participant(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', $manager->id);
        $task = $this->createTask($manager, $employee);
        $push = $this->fakePush();

        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/tasks/{$task->id}/messages", ['message' => 'Please review this.'])
            ->assertCreated()
            ->assertJsonPath('data.message', 'Please review this.');

        $this->assertInstanceOf(Message::class, Message::firstOrFail());
        $this->assertDatabaseHas('notifications', [
            'user_id' => $employee->id,
            'task_id' => $task->id,
            'type' => 'task_message',
        ]);
        $this->assertPush(
            $push,
            $employee->id,
            'New task discussion message',
            'Manager sent a message about "Sample task".',
            'task_message',
            $task->id
        );
    }

    private function fakePush(): RecordingFcmPushService
    {
        $push = new RecordingFcmPushService();
        $this->instance(FcmPushService::class, $push);

        return $push;
    }

    private function assertPush(
        RecordingFcmPushService $push,
        int $userId,
        string $title,
        string $body,
        string $type,
        ?int $taskId = null,
        ?string $status = null
    ): void {
        $calls = array_values(array_filter(
            $push->messages,
            fn (array $message) => $message['user_id'] === $userId
        ));

        $this->assertCount(1, $calls);
        $this->assertSame($title, $calls[0]['title']);
        $this->assertSame($body, $calls[0]['body']);
        $this->assertSame($type, $calls[0]['data']['type']);

        if ($taskId === null) {
            $this->assertArrayNotHasKey('task_id', $calls[0]['data']);
        } else {
            $this->assertSame((string) $taskId, $calls[0]['data']['task_id']);
        }

        if ($status !== null) {
            $this->assertSame($status, $calls[0]['data']['status']);
        }
    }

    private function createUser(string $email, string $role, ?int $parentId = null): User
    {
        return User::create([
            'name' => ucfirst(strstr($email, '@', true)),
            'email' => $email,
            'password' => Hash::make('valid-password'),
            'role' => $role,
            'status' => 'active',
            'parent_id' => $parentId,
        ]);
    }

    private function createTask(User $creator, User $assignee, string $status = 'Pending'): Task
    {
        return Task::create([
            'title' => 'Sample task',
            'created_by' => $creator->id,
            'assigned_to' => $assignee->id,
            'priority' => 'Low',
            'status' => $status,
        ]);
    }
}

class RecordingFcmPushService extends FcmPushService
{
    public array $messages = [];

    public function sendToUser(int $userId, string $title, string $body, array $data = []): void
    {
        $this->messages[] = [
            'user_id' => $userId,
            'title' => $title,
            'body' => $body,
            'data' => $data,
        ];
    }
}
