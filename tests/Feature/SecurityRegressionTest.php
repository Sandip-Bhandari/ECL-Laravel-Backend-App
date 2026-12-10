<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\Department;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecurityRegressionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_six_wrong_logins_from_one_ip_are_rate_limited_even_with_different_emails(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/login', [
                'email' => "unknown{$attempt}@example.test",
                'password' => 'incorrect',
            ])->assertUnprocessable();
        }

        $this->postJson('/api/login', [
            'email' => 'another@example.test',
            'password' => 'incorrect',
        ])->assertTooManyRequests();
    }

    public function test_login_rate_limit_is_also_shared_across_ips_for_the_same_account(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => "192.0.2.{$attempt}"])
                ->postJson('/api/login', [
                    'email' => 'account-limit@example.test',
                    'password' => 'incorrect',
                ])->assertUnprocessable();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.99'])
            ->postJson('/api/login', [
                'email' => 'account-limit@example.test',
                'password' => 'incorrect',
            ])->assertTooManyRequests();
    }

    public function test_inactive_users_cannot_log_in(): void
    {
        $user = $this->createUser('inactive@example.test', 'employee', 'inactive');

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'valid-password',
        ])->assertForbidden()
            ->assertJsonPath('message', 'Your ID is currently deactivated. Contact your admin.');
    }

    public function test_login_succeeds_when_legacy_department_column_is_still_present(): void
    {
        $user = $this->createUser('legacy-department@example.test', 'employee');
        Schema::table('users', function ($table) {
            $table->string('department')->nullable();
        });
        DB::table('users')->where('id', $user->id)->update([
            'department' => 'Legacy Operations',
        ]);

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'valid-password',
        ])
            ->assertOk()
            ->assertJsonPath('user.department', 'Legacy Operations');
    }

    public function test_failed_login_response_does_not_disclose_whether_an_account_exists(): void
    {
        $this->createUser('known-account@example.test', 'employee');

        $unknownAccount = $this->postJson('/api/login', [
            'email' => 'unknown-account@example.test',
            'password' => 'incorrect-password',
        ])->assertUnprocessable();
        $knownAccount = $this->postJson('/api/login', [
            'email' => 'known-account@example.test',
            'password' => 'incorrect-password',
        ])->assertUnprocessable();

        $this->assertSame($unknownAccount->json('message'), $knownAccount->json('message'));
        $this->assertSame($unknownAccount->json('errors'), $knownAccount->json('errors'));
    }

    public function test_login_tokens_expire_after_one_hour_instead_of_sliding_on_api_requests(): void
    {
        $this->assertSame(60, config('session.lifetime'));
        $this->assertSame(60, config('sanctum.expiration'));

        $user = $this->createUser('employee@example.test', 'employee');
        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'valid-password',
        ])->assertOk();

        $token = $response->json('employee_token');
        $tokenId = (int) explode('|', $token, 2)[0];
        $expiresAt = DB::table('personal_access_tokens')
            ->where('id', $tokenId)
            ->value('expires_at');
        $this->assertSame(
            strtotime($expiresAt),
            \Illuminate\Support\Carbon::parse($response->json('token_expires_at'))->timestamp
        );

        $this->travel(30)->minutes();
        auth()->forgetGuards();
        $this->withToken($token)->getJson('/api/profile')->assertOk();
        $this->assertSame(
            $expiresAt,
            DB::table('personal_access_tokens')
                ->where('id', $tokenId)
                ->value('expires_at')
        );

        $this->travel(31)->minutes();
        auth()->forgetGuards();
        $this->withToken($token)->getJson('/api/profile')->assertUnauthorized();
    }

    public function test_login_requires_a_password_for_every_role(): void
    {
        $user = $this->createUser('employee@example.test', 'employee');

        $this->postJson('/api/login', ['email' => $user->email])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');
    }

    public function test_web_pages_use_nonce_and_hash_based_script_policies(): void
    {
        $response = $this->get('/login')->assertOk();
        $policy = (string) $response->headers->get('Content-Security-Policy');

        $this->assertStringContainsString('script-src-attr \'unsafe-hashes\'', $policy);
        $this->assertStringNotContainsString('script-src \'unsafe-inline\'', $policy);
        $this->assertStringNotContainsString('script-src-attr \'unsafe-inline\'', $policy);
        $this->assertTrue($response->headers->has('X-Frame-Options'));
        $this->assertMatchesRegularExpression('/nonce="[A-Za-z0-9+\\/=]+"/', $response->getContent());
    }

    public function test_privacy_policy_is_public_and_explains_data_and_deletion_requests(): void
    {
        $this->get('/security-policy')
            ->assertOk()
            ->assertSee('Information processed')
            ->assertSee('Firebase Cloud Messaging')
            ->assertSee('request access, correction, or deletion')
            ->assertSee('https://sandip-bhandari.github.io/Sandip-Bhandari/contact.html');
    }

    public function test_super_admin_receives_an_admin_token(): void
    {
        $superAdmin = $this->createUser('super-admin@example.test', 'super_admin');

        $response = $this->postJson('/api/login', [
            'email' => $superAdmin->email,
            'password' => 'valid-password',
        ])
            ->assertOk()
            ->assertJsonPath('has_admin_access', true)
            ->assertJsonPath('employee_token', null);

        $this->assertIsString($response->json('admin_token'));
    }

    public function test_admin_cannot_login_through_employee_role(): void
    {
        $admin = $this->createUser('admin@example.test', 'admin');

        $this->postJson('/api/login', [
            'email' => $admin->email,
            'password' => 'valid-password',
            'role' => 'employee',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');
    }

    public function test_dual_role_user_receives_both_profile_tokens_only_when_flagged(): void
    {
        $user = $this->createUser('dual-user@example.test', 'admin,employee');
        $user->forceFill(['is_dual_role' => true])->save();

        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'valid-password',
            'role' => 'employee',
        ])
            ->assertOk()
            ->assertJsonPath('is_dual_role', true)
            ->assertJsonPath('can_switch_profile', true);

        $this->assertIsString($response->json('admin_token'));
        $this->assertIsString($response->json('employee_token'));
    }

    public function test_multi_role_user_without_dual_role_flag_gets_only_requested_profile_token(): void
    {
        $user = $this->createUser('single-profile@example.test', 'admin,employee');

        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'valid-password',
            'role' => 'employee',
        ])
            ->assertOk()
            ->assertJsonPath('is_dual_role', false)
            ->assertJsonPath('can_switch_profile', false)
            ->assertJsonPath('admin_token', null);

        $this->assertIsString($response->json('employee_token'));
    }

    public function test_employee_profile_token_cannot_use_admin_permissions_for_a_dual_role_account(): void
    {
        $dualUser = $this->createUser('dual-user@example.test', 'admin,employee');
        $dualUser->forceFill(['is_dual_role' => true])->save();
        $employee = $this->createUser('employee@example.test', 'employee', 'active', $dualUser->id);
        $otherAdmin = $this->createUser('other-admin@example.test', 'admin');
        $ownAdminTask = $this->createTask($dualUser, $employee, 'Admin-created task');
        $assignedTask = $this->createTask($otherAdmin, $dualUser, 'Employee-assigned task');

        $tokens = $this->postJson('/api/login', [
            'email' => $dualUser->email,
            'password' => 'valid-password',
            'role' => 'employee',
        ])->assertOk();

        $this->withToken($tokens->json('employee_token'))
            ->getJson('/api/dashboard')
            ->assertForbidden();

        $this->getJson('/api/tasks')
            ->assertOk()
            ->assertJsonFragment(['title' => 'Employee-assigned task'])
            ->assertJsonMissing(['title' => 'Admin-created task']);

        auth()->forgetGuards();
        $this->withToken($tokens->json('admin_token'))
            ->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('stats.total', 1);

        $this->assertDatabaseHas('tasks', ['id' => $ownAdminTask->id]);
        $this->assertDatabaseHas('tasks', ['id' => $assignedTask->id]);
    }

    public function test_protected_user_fields_are_not_mass_assignable_or_serialized(): void
    {
        $employee = $this->createUser('employee@example.test', 'employee');
        $employee->fill([
            'role' => 'super_admin',
            'status' => 'inactive',
            'parent_id' => 999,
            'is_dual_role' => true,
            'fcm_token' => 'private-device-token',
        ])->save();

        $this->assertDatabaseHas('users', [
            'id' => $employee->id,
            'role' => 'employee',
            'status' => 'active',
            'parent_id' => null,
            'is_dual_role' => false,
        ]);
        $this->assertArrayNotHasKey('fcm_token', $employee->fresh()->toArray());
    }

    public function test_employee_cannot_create_an_administrator(): void
    {
        $employee = $this->createUser('employee@example.test', 'employee');

        $this->actingAs($employee, 'sanctum')
            ->postJson('/api/employees', [
                'name' => 'New Admin',
                'email' => 'new-admin@example.test',
                'password' => 'unique-secure-password',
                'role' => 'admin',
            ])
            ->assertForbidden();
    }

    public function test_admin_can_create_another_administrator(): void
    {
        $admin = $this->createUser('admin@example.test', 'admin');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/employees', [
                'name' => 'New Admin',
                'email' => 'new-admin@example.test',
                'password' => 'unique-secure-password',
                'role' => 'admin',
            ])
            ->assertCreated()
            ->assertJsonPath('user.role', 'admin');
    }

    public function test_admin_can_create_dual_user_with_department_and_profile_details(): void
    {
        $admin = $this->createUser('admin@example.test', 'admin');
        $department = Department::create(['name' => 'Engineering', 'code' => 'ENG']);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/employees', [
                'name' => 'Dual User',
                'email' => 'dual-user@example.test',
                'phone' => '555-0100',
                'designation' => 'Developer',
                'password' => 'unique-secure-password',
                'department_id' => $department->id,
                'role' => 'admin,employee',
            ])
            ->assertCreated()
            ->assertJsonPath('user.is_dual_role', true)
            ->assertJsonPath('user.department_id', $department->id)
            ->assertJsonPath('user.department', 'Engineering');

        $this->assertDatabaseHas('users', [
            'email' => 'dual-user@example.test',
            'parent_id' => $admin->id,
            'phone' => '555-0100',
            'designation' => 'Developer',
            'department_id' => $department->id,
            'role' => 'admin,employee',
            'is_dual_role' => true,
        ]);
    }

    public function test_admin_only_sees_users_and_tasks_they_created(): void
    {
        $admin = $this->createUser('admin@example.test', 'admin');
        $employee = $this->createUser('employee@example.test', 'employee', 'active', $admin->id);
        $otherAdmin = $this->createUser('other-admin@example.test', 'admin');
        $otherEmployee = $this->createUser('other-employee@example.test', 'employee', 'active', $otherAdmin->id);
        $ownTask = $this->createTask($admin, $employee, 'My task');
        $otherTask = $this->createTask($otherAdmin, $otherEmployee, 'Other task');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/employees')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonFragment(['id' => $employee->id])
            ->assertJsonMissing(['id' => $admin->id]);

        $this->getJson('/api/tasks')
            ->assertOk()
            ->assertJsonFragment(['title' => 'My task'])
            ->assertJsonMissing(['title' => 'Other task']);

        $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('stats.total', 1)
            ->assertJsonPath('active_workforce', 1);

        $this->getJson("/api/tasks/{$otherTask->id}")->assertForbidden();
        $this->getJson("/api/tasks/{$otherTask->id}/messages")->assertForbidden();
        $this->assertDatabaseHas('tasks', ['id' => $ownTask->id]);
    }

    public function test_departments_are_shared_across_users(): void
    {
        $department = Department::create(['name' => 'Shared Operations', 'code' => 'OPS']);
        $user = $this->createUser('employee@example.test', 'employee');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/departments')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $department->id,
                'name' => 'Shared Operations',
            ]);
    }

    public function test_employee_directory_returns_legacy_department_labels_without_server_error(): void
    {
        $admin = $this->createUser('admin@example.test', 'admin');
        $employee = $this->createUser('employee@example.test', 'employee', 'active', $admin->id);
        Schema::table('users', function ($table) {
            $table->string('department')->nullable();
        });
        DB::table('users')->where('id', $employee->id)->update([
            'department' => 'Legacy Operations',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/employees')
            ->assertOk()
            ->assertJsonPath('0.department', 'Legacy Operations');
    }

    public function test_department_list_can_show_existing_inactive_entries_and_create_missing_departments(): void
    {
        $admin = $this->createUser('admin@example.test', 'admin');
        $employee = $this->createUser('employee@example.test', 'employee');
        $active = Department::create(['name' => 'Active Operations', 'code' => 'ACT']);
        $inactive = Department::create([
            'name' => 'Legacy Operations',
            'code' => 'LEG',
            'is_active' => false,
        ]);

        $this->getJson('/api/departments')
            ->assertUnauthorized();

        $this->actingAs($employee, 'sanctum')
            ->getJson('/api/departments')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonFragment(['id' => $active->id, 'name' => 'Active Operations']);

        $this->actingAs($employee, 'sanctum')
            ->getJson('/api/departments?include_inactive=1')
            ->assertForbidden();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/departments?include_inactive=1')
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonFragment(['id' => $inactive->id, 'name' => 'Legacy Operations', 'is_active' => false]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/departments', ['name' => 'New Operations'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'New Operations');

        $this->assertDatabaseHas('departments', ['name' => 'New Operations', 'is_active' => true]);
    }

    public function test_admin_can_add_an_existing_employee_to_team_without_creating_a_duplicate_account(): void
    {
        $originalAdmin = $this->createUser('original-admin@example.test', 'admin');
        $otherAdmin = $this->createUser('other-admin@example.test', 'admin');
        $employee = $this->createUser('shared-employee@example.test', 'employee', 'active', $originalAdmin->id);

        $this->actingAs($otherAdmin, 'sanctum')
            ->getJson('/api/employees/available')
            ->assertOk()
            ->assertJsonFragment(['id' => $employee->id]);

        $this->postJson("/api/employees/{$employee->id}/attach")
            ->assertOk()
            ->assertJsonPath('user.id', $employee->id);

        $this->assertSame(3, User::count());
        $this->assertDatabaseHas('admin_employee', [
            'admin_id' => $otherAdmin->id,
            'employee_id' => $employee->id,
        ]);

        $this->getJson('/api/employees')
            ->assertOk()
            ->assertJsonFragment(['id' => $employee->id]);
        $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('active_workforce', 1);

        $taskResponse = $this->postJson('/api/admin/tasks', [
            'title' => 'Shared account task',
            'assigned_to' => $employee->id,
            'priority' => 'Low',
        ])->assertCreated();

        $this->actingAs($originalAdmin, 'sanctum')
            ->getJson('/api/employees')
            ->assertOk()
            ->assertJsonFragment(['id' => $employee->id]);

        $secondTaskResponse = $this->postJson('/api/admin/tasks', [
            'title' => 'Original admin task',
            'assigned_to' => $employee->id,
            'priority' => 'Medium',
        ])->assertCreated();

        $this->actingAs($employee, 'sanctum')
            ->getJson('/api/employee/tasks')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment([
                'id' => $taskResponse->json('task.id'),
                'title' => 'Shared account task',
            ])
            ->assertJsonFragment([
                'id' => $secondTaskResponse->json('task.id'),
                'title' => 'Original admin task',
            ]);
    }

    public function test_users_can_view_their_profile_and_admins_can_view_only_subordinate_profiles(): void
    {
        $admin = $this->createUser('admin@example.test', 'admin');
        $employee = $this->createUser('employee@example.test', 'employee', 'active', $admin->id);
        $otherAdmin = $this->createUser('other-admin@example.test', 'admin');
        $otherEmployee = $this->createUser('other-employee@example.test', 'employee', 'active', $otherAdmin->id);

        $this->getJson('/api/profile')->assertUnauthorized();
        $this->getJson("/api/employees/{$employee->id}")->assertUnauthorized();

        $this->actingAs($employee, 'sanctum')
            ->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('user.id', $employee->id)
            ->assertJsonPath('user.status', 'active')
            ->assertJsonMissingPath('user.password');

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/employees/{$employee->id}")
            ->assertOk()
            ->assertJsonPath('user.id', $employee->id)
            ->assertJsonMissingPath('user.password');

        $this->getJson("/api/employees/{$otherEmployee->id}")->assertForbidden();
    }

    public function test_admin_cannot_delete_users_or_tasks_but_can_change_user_status(): void
    {
        $admin = $this->createUser('admin@example.test', 'admin');
        $employee = $this->createUser('employee@example.test', 'employee', 'active', $admin->id);
        $task = $this->createTask($admin, $employee, 'Status check');

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/employees/{$employee->id}")
            ->assertForbidden();

        $this->deleteJson("/api/admin/tasks/{$task->id}")->assertForbidden();
        $this->assertDatabaseHas('tasks', ['id' => $task->id]);

        $this->putJson("/api/employees/{$employee->id}", ['status' => 'inactive'])->assertOk();
        $this->assertDatabaseHas('users', ['id' => $employee->id, 'status' => 'inactive']);
    }

    public function test_employee_creation_requires_a_unique_password_input(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/employees', [
                'name' => 'New Employee',
                'email' => 'new-employee@example.test',
                'role' => 'employee',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');
    }

    public function test_employee_creation_does_not_log_the_submitted_password(): void
    {
        Log::spy();
        $manager = $this->createUser('manager@example.test', 'manager');
        $password = 'unique-secure-password';

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/employees', [
                'name' => 'New Employee',
                'email' => 'new-employee@example.test',
                'password' => $password,
                'role' => 'employee',
            ])
            ->assertCreated();

        Log::shouldHaveReceived('info')
            ->once()
            ->withArgs(fn (...$arguments) => !str_contains(json_encode($arguments), $password));
    }

    public function test_manager_cannot_create_an_admin(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/employees', [
                'name' => 'New Admin',
                'email' => 'new-admin@example.test',
                'password' => 'unique-secure-password',
                'role' => 'admin',
            ])
            ->assertForbidden();
    }

    public function test_html_task_attachment_is_rejected(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');

        $this->actingAs($manager, 'sanctum')
            ->post('/api/admin/tasks', [
                'title' => 'Upload test',
                'priority' => 'Low',
                'attachment' => UploadedFile::fake()->createWithContent('payload.html', '<h1>not allowed</h1>'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('attachment');
    }

    public function test_task_attachments_are_private_and_limited_to_task_participants(): void
    {
        Storage::fake('local');

        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', 'active', $manager->id);
        $outsider = $this->createUser('outsider@example.test', 'employee');
        $task = $this->createTask($manager, $employee, 'Private attachment task');
        $path = "tasks/{$task->id}/report.pdf";
        Storage::disk('local')->put($path, 'private document');

        $attachment = TaskAttachment::create([
            'task_id' => $task->id,
            'uploaded_by' => $manager->id,
            'file_name' => 'report.pdf',
            'file_path' => $path,
            'mime_type' => 'application/pdf',
            'file_size' => 16,
        ]);

        $this->actingAs($manager, 'sanctum')
            ->get("/api/tasks/{$task->id}/attachments/{$attachment->id}")
            ->assertOk()
            ->assertHeader('content-disposition');

        $this->actingAs($outsider, 'sanctum')
            ->getJson("/api/tasks/{$task->id}/attachments/{$attachment->id}")
            ->assertForbidden();
    }

    public function test_tasks_cannot_be_assigned_to_inactive_users(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $inactiveEmployee = $this->createUser('inactive@example.test', 'employee', 'inactive', $manager->id);

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/admin/tasks', [
                'title' => 'Inactive assignment',
                'assigned_to' => $inactiveEmployee->id,
                'priority' => 'Low',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Tasks can only be assigned to active users.');
    }

    public function test_uploaded_task_attachment_is_stored_on_the_private_disk(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', 'active', $manager->id);

        $response = $this->actingAs($manager, 'sanctum')
            ->post('/api/admin/tasks', [
                'title' => 'Private upload',
                'assigned_to' => $employee->id,
                'priority' => 'Low',
                'attachment' => UploadedFile::fake()->create('report.pdf', 20, 'application/pdf'),
            ], ['Accept' => 'application/json'])
            ->assertCreated();

        $attachment = TaskAttachment::firstOrFail();
        Storage::disk('local')->assertExists($attachment->file_path);
        Storage::disk('public')->assertMissing($attachment->file_path);
        $response->assertJsonPath(
            'task.attachments.0.url',
            route('tasks.attachments.show', ['task' => $attachment->task_id, 'attachment' => $attachment->id])
        );
    }

    public function test_attachment_migration_command_moves_legacy_files_to_private_storage(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', 'active', $manager->id);
        $task = $this->createTask($manager, $employee, 'Legacy attachment task');
        $path = "tasks/{$task->id}/legacy.pdf";
        Storage::disk('public')->put($path, 'legacy private content');

        TaskAttachment::create([
            'task_id' => $task->id,
            'uploaded_by' => $manager->id,
            'file_name' => 'legacy.pdf',
            'file_path' => $path,
            'mime_type' => 'application/pdf',
            'file_size' => 22,
        ]);

        $this->artisan('task-attachments:secure')->assertExitCode(0);

        Storage::disk('local')->assertExists($path);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_running_database_seeder_does_not_remove_existing_task_data(): void
    {
        $creator = $this->createUser('creator@example.test', 'admin');
        $assignee = $this->createUser('assignee@example.test', 'employee');
        $task = $this->createTask($creator, $assignee, 'Preserved by seed');

        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseHas('users', ['id' => $creator->id]);
        $this->assertDatabaseHas('users', ['id' => $assignee->id]);
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'title' => 'Preserved by seed']);
    }

    public function test_deleting_a_user_deactivates_them_without_deleting_reports_or_messages(): void
    {
        $admin = $this->createUser('admin@example.test', 'super_admin');
        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', 'active', $manager->id);
        $task = $this->createTask($manager, $employee, 'Preserved task');
        $message = Message::create([
            'task_id' => $task->id,
            'user_id' => $employee->id,
            'message' => 'Preserved message',
        ]);
        $manager->createToken('test-token');

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/employees/{$manager->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Staff account deactivated.');

        $this->assertDatabaseHas('users', ['id' => $manager->id, 'status' => 'inactive']);
        $this->assertDatabaseHas('users', ['id' => $employee->id, 'parent_id' => $manager->id]);
        $this->assertDatabaseHas('messages', ['id' => $message->id]);
        $this->assertSame(0, $manager->tokens()->count());
    }

    public function test_database_parent_deletion_does_not_cascade_to_reporting_users(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', 'active', $manager->id);

        $manager->delete();

        $this->assertDatabaseHas('users', ['id' => $employee->id, 'parent_id' => null]);
    }

    public function test_employee_cannot_access_admin_dashboard_or_department_tree(): void
    {
        $employee = $this->createUser('employee@example.test', 'employee');

        $this->actingAs($employee, 'sanctum')
            ->getJson('/api/dashboard')
            ->assertForbidden();

        $this->getJson('/api/departments/tree')
            ->assertForbidden();

        $this->getJson('/api/employees')
            ->assertForbidden();
    }

    public function test_manager_can_only_view_team_tasks_and_chats(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $subordinate = $this->createUser('employee@example.test', 'employee', 'active', $manager->id);
        $outsider = $this->createUser('outsider@example.test', 'employee');

        $teamTask = $this->createTask($manager, $subordinate, 'Team task');
        $outsideTask = $this->createTask($outsider, $outsider, 'Outside task');
        Message::create([
            'task_id' => $teamTask->id,
            'user_id' => $subordinate->id,
            'message' => 'Team message',
        ]);

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/tasks')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonFragment(['title' => 'Team task'])
            ->assertJsonMissing(['title' => 'Outside task']);

        $this->getJson("/api/tasks/{$teamTask->id}/messages")
            ->assertOk()
            ->assertJsonFragment(['message' => 'Team message']);

        $this->getJson("/api/tasks/{$outsideTask->id}")
            ->assertForbidden();
        $this->getJson("/api/tasks/{$outsideTask->id}/messages")
            ->assertForbidden();
    }

    public function test_employee_only_sees_tasks_assigned_to_their_user_id(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', 'active', $manager->id);
        $otherEmployee = $this->createUser('other@example.test', 'employee', 'active', $manager->id);
        $assignedTask = $this->createTask($manager, $employee, 'Assigned task');
        $createdButUnassignedTask = $this->createTask($employee, $otherEmployee, 'Not assigned to creator');

        $this->actingAs($employee, 'sanctum')
            ->getJson('/api/employee/tasks')
            ->assertOk()
            ->assertJsonFragment(['title' => 'Assigned task'])
            ->assertJsonMissing(['title' => 'Not assigned to creator']);

        $this->getJson('/api/tasks')
            ->assertOk()
            ->assertJsonFragment(['title' => 'Assigned task'])
            ->assertJsonMissing(['title' => 'Not assigned to creator']);

        $this->getJson("/api/tasks/{$createdButUnassignedTask->id}")
            ->assertForbidden();
        $this->getJson("/api/tasks/{$createdButUnassignedTask->id}/messages")
            ->assertForbidden();
        $this->getJson("/api/tasks/{$assignedTask->id}")
            ->assertOk();
    }

    public function test_only_the_assignee_can_change_task_status(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $assignee = $this->createUser('assignee@example.test', 'employee', 'active', $manager->id);
        $otherEmployee = $this->createUser('other@example.test', 'employee', 'active', $manager->id);
        $task = $this->createTask($manager, $assignee, 'Assigned task');

        $this->actingAs($otherEmployee, 'sanctum')
            ->putJson("/api/employee/tasks/{$task->id}", ['status' => 'In Progress'])
            ->assertForbidden();

        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => 'Pending',
        ]);

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/admin/tasks/{$task->id}", ['status' => 'In Progress'])
            ->assertForbidden();

        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => 'Pending',
        ]);
    }

    public function test_manager_assigned_a_superior_created_task_cannot_edit_its_details(): void
    {
        $admin = $this->createUser('admin@example.test', 'admin');
        $manager = $this->createUser('manager@example.test', 'manager', 'active', $admin->id);
        $task = $this->createTask($admin, $manager, 'Superior-created task');

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/admin/tasks/{$task->id}", ['title' => 'Changed by manager'])
            ->assertForbidden();
        $this->deleteJson("/api/admin/tasks/{$task->id}")->assertForbidden();

        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'title' => 'Superior-created task',
        ]);
    }

    public function test_completed_task_cannot_be_reopened_by_assignee_or_creator(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', 'active', $manager->id);
        $task = $this->createTask($manager, $employee, 'Completed task');
        $task->forceFill(['status' => 'Completed'])->save();

        $this->actingAs($employee, 'sanctum')
            ->putJson("/api/employee/tasks/{$task->id}", ['status' => 'In Progress'])
            ->assertForbidden();

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/admin/tasks/{$task->id}", ['status' => 'In Progress'])
            ->assertForbidden();

        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'status' => 'Completed']);
    }

    public function test_manager_dashboard_is_scoped_to_own_and_subordinate_tasks(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $subordinate = $this->createUser('employee@example.test', 'employee', 'active', $manager->id);
        $outsider = $this->createUser('outsider@example.test', 'employee');

        $this->createTask($manager, $subordinate, 'Team task');
        $this->createTask($outsider, $outsider, 'Outside task');

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('stats.total', 1)
            ->assertJsonPath('active_workforce', 2);
    }

    public function test_employee_password_updates_require_at_least_twelve_characters(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', 'active', $manager->id);

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/employees/{$employee->id}", ['password' => '12345678901'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');
    }

    public function test_password_change_requires_actor_password_and_revokes_target_tokens(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', 'active', $manager->id);
        $employee->createToken('existing-device');

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/employees/{$employee->id}", ['password' => 'new-secure-password'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_password');

        $this->putJson("/api/employees/{$employee->id}", [
            'password' => 'new-secure-password',
            'current_password' => 'valid-password',
        ])->assertOk();

        $this->assertSame(0, $employee->tokens()->count());
        $this->assertTrue(Hash::check('new-secure-password', $employee->fresh()->password));
    }

    public function test_task_lists_are_paginated_and_task_creation_rejects_completed_status(): void
    {
        $manager = $this->createUser('manager@example.test', 'manager');
        $employee = $this->createUser('employee@example.test', 'employee', 'active', $manager->id);
        for ($i = 1; $i <= 30; $i++) {
            $this->createTask($manager, $employee, "Task {$i}");
        }

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/tasks?per_page=10')
            ->assertOk()
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('per_page', 10)
            ->assertJsonPath('last_page', 3);

        $this->postJson('/api/admin/tasks', [
            'title' => 'Premature completion',
            'assigned_to' => $employee->id,
            'priority' => 'Low',
            'status' => 'Completed',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->postJson('/api/admin/tasks', [
            'title' => 'Past-due task',
            'assigned_to' => $employee->id,
            'priority' => 'Low',
            'due_date' => today()->subDay()->format('Y-m-d'),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('due_date');

        $this->postJson('/api/admin/tasks', [
            'title' => 'Oversized description',
            'assigned_to' => $employee->id,
            'priority' => 'Low',
            'description' => str_repeat('x', 5001),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('description');
    }

    public function test_department_normalization_preserves_legacy_labels_and_can_roll_back(): void
    {
        $alpha = Department::create(['name' => 'Alpha Department', 'code' => 'ALPHA']);
        $beta = Department::create(['name' => 'Beta Department', 'code' => 'BETA']);
        $user = $this->createUser('employee@example.test', 'employee');
        $user->forceFill(['department_id' => $alpha->id])->save();

        Artisan::call('migrate:rollback', ['--step' => 1, '--force' => true]);
        $this->assertTrue(Schema::hasColumn('users', 'department'));
        $this->assertTrue(Schema::hasColumn('users', 'department_id'));

        DB::table('users')->where('id', $user->id)->update([
            'department' => 'BETA',
            'department_id' => $alpha->id,
        ]);
        Artisan::call('migrate', ['--force' => true]);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'department_id' => $beta->id,
        ]);
        $this->assertFalse(Schema::hasColumn('users', 'department'));

        Artisan::call('migrate:rollback', ['--step' => 1, '--force' => true]);
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'department' => 'BETA',
            'department_id' => $beta->id,
        ]);
    }

    private function createUser(string $email, string $role, string $status = 'active', ?int $parentId = null): User
    {
        $user = new User();
        $user->fill([
            'name' => ucfirst(strstr($email, '@', true)),
            'email' => $email,
            'password' => Hash::make('valid-password'),
        ]);
        $user->forceFill([
            'role' => $role,
            'status' => $status,
            'parent_id' => $parentId,
        ])->save();

        return $user;
    }

    private function createTask(User $creator, User $assignee, string $title): Task
    {
        return Task::create([
            'title' => $title,
            'created_by' => $creator->id,
            'assigned_to' => $assignee->id,
            'priority' => 'Low',
        ]);
    }
}
