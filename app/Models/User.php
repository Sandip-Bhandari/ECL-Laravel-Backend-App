<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'phone',
        'designation',
        'branch',
        'department_id',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'fcm_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
    ];

    // --- RELATIONSHIPS ---

    
    // Department records are shared and linked by department_id.
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    // 2. Is user ka boss / parent kaun hai
    public function parent()
    {
        return $this->belongsTo(User::class, 'parent_id');
    }

    // 3. Is user ke under direct kaun-kaun se employees/subordinates hain
    public function children()
    {
        return $this->hasMany(User::class, 'parent_id');
    }

    // 4. Alias for children (Task assignment code ko aur readable banane ke liye)
    public function subordinates()
    {
        return $this->hasMany(User::class, 'parent_id');
    }

    public function teamMembers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'admin_employee', 'admin_id', 'employee_id')
            ->withTimestamps();
    }

    public function teamAdmins(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'admin_employee', 'employee_id', 'admin_id')
            ->withTimestamps();
    }
}