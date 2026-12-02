<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $createdDepartmentId = !Schema::hasColumn('users', 'department_id');
        if ($createdDepartmentId) {
            Schema::table('users', function (Blueprint $table) {
                $table->foreignId('department_id')
                    ->nullable()
                    ->constrained('departments')
                    ->nullOnDelete();
            });
        }

        Schema::create('user_department_migration_state', function (Blueprint $table) {
            $table->boolean('created_department_id');
        });
        DB::table('user_department_migration_state')->insert([
            'created_department_id' => $createdDepartmentId,
        ]);

        if (Schema::hasColumn('users', 'department')) {
            Schema::create('user_department_legacy_values', function (Blueprint $table) {
                $table->unsignedBigInteger('user_id')->primary();
                $table->string('department')->nullable();
            });

            DB::table('users')
                ->orderBy('id')
                ->chunkById(500, function ($users) {
                    foreach ($users as $user) {
                        DB::table('user_department_legacy_values')->insert([
                            'user_id' => $user->id,
                            'department' => $user->department,
                        ]);
                    }
                });

            DB::table('users')
                ->whereNotNull('department')
                ->where('department', '!=', '')
                ->orderBy('id')
                ->chunkById(500, function ($users) {
                    foreach ($users as $user) {
                        $legacyName = trim($user->department);
                        if ($legacyName === '') {
                            continue;
                        }

                        $department = DB::table('departments')
                            ->where(function ($query) use ($legacyName) {
                                $query->where('name', $legacyName)->orWhere('code', $legacyName);
                            })
                            ->first();

                        if (!$department && ctype_digit($legacyName)) {
                            $department = DB::table('departments')->where('id', $legacyName)->first();
                        }

                        $departmentId = $department->id ?? DB::table('departments')->insertGetId([
                            'name' => $legacyName,
                            'is_active' => false,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);

                        DB::table('users')->where('id', $user->id)->update([
                            'department_id' => $departmentId,
                        ]);
                    }
                });

            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('department');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasColumn('users', 'department')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('department')->nullable();
            });
        }

        if (Schema::hasTable('user_department_legacy_values')) {
            DB::table('users')
                ->whereIn('id', DB::table('user_department_legacy_values')->select('user_id'))
                ->orderBy('id')
                ->chunkById(500, function ($users) {
                    foreach ($users as $user) {
                        $legacyValue = DB::table('user_department_legacy_values')
                            ->where('user_id', $user->id)
                            ->value('department');
                        DB::table('users')->where('id', $user->id)->update([
                            'department' => $legacyValue,
                        ]);
                    }
                });
        }

        if (Schema::hasColumn('users', 'department_id')) {
            DB::table('users')
                ->whereNull('department')
                ->whereNotNull('department_id')
                ->when(
                    Schema::hasTable('user_department_legacy_values'),
                    fn ($query) => $query->whereNotIn(
                        'id',
                        DB::table('user_department_legacy_values')->select('user_id')
                    )
                )
                ->orderBy('id')
                ->get(['id', 'department_id'])
                ->each(function ($user) {
                    $department = DB::table('departments')->where('id', $user->department_id)->first();
                    if ($department) {
                        DB::table('users')->where('id', $user->id)->update([
                            'department' => $department->name,
                        ]);
                    }
                });
        }

        $createdDepartmentId = Schema::hasTable('user_department_migration_state')
            && (bool) DB::table('user_department_migration_state')->value('created_department_id');

        Schema::dropIfExists('user_department_legacy_values');
        Schema::dropIfExists('user_department_migration_state');

        if ($createdDepartmentId && Schema::hasColumn('users', 'department_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropConstrainedForeignId('department_id');
            });
        }
    }
};
