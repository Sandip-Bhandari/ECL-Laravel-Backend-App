<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\AppNotification;
use App\Models\DeviceToken;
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
        config(['queue.default' => 'sync']);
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
        $this->assertSame((string) $employee->id, $push->messages[0]['data']['assigned_to']);
        $this->assertSame('Assigned task', $push->messages[0]['data']['task_title']);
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
        $previousAssigneePush = collect($push->messages)->firstWhere('user_id', $previousAssignee->id);
        $this->assertSame((string) $newAssignee->id, $previousAssigneePush['data']['assigned_to']);
        $this->assertSame((string) $previousAssignee->id, $previousAssigneePush['data']['previous_assignee_id']);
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
        $this->assertSame((string) $employee->id, $push->messages[0]['data']['assigned_to']);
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

    public function test_task_creator_can_reject_a_completion_request(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', $manager->id);
        $task = $this->createTask($manager, $employee, 'Approval for Completed');
        $this->fakePush();

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/admin/tasks/{$task->id}", ['status' => 'In Progress'])
            ->assertOk();

        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => 'In Progress',
            'completed_at' => null,
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $employee->id,
            'task_id' => $task->id,
            'title' => 'Task Completion Rejected',
        ]);
    }

    public function test_task_creator_cannot_approve_completion_of_a_task_assigned_to_themself(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $task = Task::create([
            'title' => 'Self-assigned task',
            'created_by' => $manager->id,
            'assigned_to' => $manager->id,
            'priority' => 'Low',
            'status' => 'Approval for Completed',
        ]);

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/admin/tasks/{$task->id}", ['status' => 'Completed'])
            ->assertForbidden();

        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => 'Approval for Completed',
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
            'task_deleted',
            $task->id
        );
    }

    public function test_active_task_reminders_repeat_hourly_during_office_hours_only(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', $manager->id);
        $this->createTask($manager, $employee, 'Pending');
        $this->createTask($manager, $employee, 'In Progress');
        $this->createTask($manager, $employee, 'Approval for Completed');
        $this->createTask($manager, $employee, 'Completed');
        $push = $this->fakePush();
        $controller = app(\App\Http\Controllers\Api\NotificationController::class);

        $this->travelTo(now()->setTime(9, 29));
        $controller->sendActiveTaskReminders();
        $this->assertSame(0, AppNotification::where('type', 'active_task_reminder')->count());

        $this->travelTo(now()->setTime(9, 30));
        $controller->sendActiveTaskReminders();
        $controller->sendActiveTaskReminders();

        $this->assertSame(2, AppNotification::where('type', 'active_task_reminder')->count());
        $this->assertCount(2, $push->messages);

        $this->travelTo(now()->setTime(10, 30));
        $controller->sendActiveTaskReminders();
        $this->assertSame(4, AppNotification::where('type', 'active_task_reminder')->count());
        $this->assertCount(4, $push->messages);

        $this->travelTo(now()->setTime(17, 30));
        $controller->sendActiveTaskReminders();
        $this->assertSame(6, AppNotification::where('type', 'active_task_reminder')->count());
        $this->assertCount(6, $push->messages);

        $this->travelTo(now()->setTime(18, 0));
        $controller->sendActiveTaskReminders();
        $this->assertSame(6, AppNotification::where('type', 'active_task_reminder')->count());
        $this->assertCount(6, $push->messages);
    }

    public function test_employee_can_fetch_only_active_tasks_for_notification_sync(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', $manager->id);
        $this->createTask($manager, $employee, 'Pending');
        $this->createTask($manager, $employee, 'In Progress');
        $this->createTask($manager, $employee, 'Approval for Completed');
        $this->createTask($manager, $employee, 'Completed');

        $this->actingAs($employee, 'sanctum')
            ->getJson('/api/employee/tasks?active_only=1&per_page=100')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('total', 2);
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

    public function test_chat_history_is_paginated(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', $manager->id);
        $task = $this->createTask($manager, $employee);

        for ($index = 1; $index <= 55; $index++) {
            Message::create([
                'task_id' => $task->id,
                'user_id' => $employee->id,
                'message' => "Message {$index}",
            ]);
        }

        $this->actingAs($manager, 'sanctum')
            ->getJson("/api/tasks/{$task->id}/messages")
            ->assertOk()
            ->assertJsonCount(50, 'data')
            ->assertJsonPath('meta.per_page', 50)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.total', 55);
    }

    public function test_fcm_delivery_continues_after_a_device_token_failure(): void
    {
        $user = $this->createUser('employee@example.test', 'employee');
        DeviceToken::create([
            'user_id' => $user->id,
            'device_token' => str_repeat('a', 150),
            'platform' => 'android',
        ]);
        DeviceToken::create([
            'user_id' => $user->id,
            'device_token' => str_repeat('b', 150),
            'platform' => 'android',
        ]);

        $attempts = 0;
        $messaging = $this->createMock(\Kreait\Firebase\Contract\Messaging::class);
        $messaging->expects($this->exactly(2))
            ->method('send')
            ->willReturnCallback(function () use (&$attempts): array {
                if (++$attempts === 1) {
                    throw new \RuntimeException('invalid device token');
                }

                return [];
            });
        $this->app->instance(\Kreait\Firebase\Contract\Messaging::class, $messaging);
        $this->assertSame(2, DeviceToken::where('user_id', $user->id)->count());
        app(FcmPushService::class)->sendToUser($user->id, 'Title', 'Body');

        $this->assertSame(2, $attempts);
    }

    public function test_android_fcm_messages_are_high_priority_data_only(): void
    {
        $user = $this->createUser('employee@example.test', 'employee');
        DeviceToken::create([
            'user_id' => $user->id,
            'device_token' => str_repeat('a', 150),
            'platform' => 'android',
        ]);
        DeviceToken::create([
            'user_id' => $user->id,
            'device_token' => str_repeat('b', 150),
            'platform' => 'ios',
        ]);

        $messages = [];
        $messaging = $this->createMock(\Kreait\Firebase\Contract\Messaging::class);
        $messaging->expects($this->exactly(2))
            ->method('send')
            ->willReturnCallback(function ($message) use (&$messages): array {
                $messages[] = $message->jsonSerialize();

                return [];
            });
        $this->app->instance(\Kreait\Firebase\Contract\Messaging::class, $messaging);

        app(FcmPushService::class)->sendToUser($user->id, 'Task update', 'Task changed.', [
            'type' => 'task_status',
        ]);

        $androidMessage = collect($messages)->first(fn (array $message) => isset($message['android']));
        $iosMessage = collect($messages)->first(fn (array $message) => isset($message['notification']));
        $this->assertNotNull($androidMessage);
        $this->assertArrayNotHasKey('notification', $androidMessage);
        $this->assertSame('high', $androidMessage['android']['priority']);
        $this->assertSame('Task update', $androidMessage['data']['title']);
        $this->assertSame('Task changed.', $androidMessage['data']['body']);
        $this->assertNotNull($iosMessage);
        $this->assertSame('Task update', $iosMessage['notification']['title']);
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
        $user = new User();
        $user->fill([
            'name' => ucfirst(strstr($email, '@', true)),
            'email' => $email,
            'password' => Hash::make('valid-password'),
        ]);
        $user->forceFill(['role' => $role, 'status' => 'active', 'parent_id' => $parentId])->save();

        return $user;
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

    public function __construct()
    {
    }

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
