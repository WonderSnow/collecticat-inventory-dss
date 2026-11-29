<?php

namespace App\Models;

use Laravel\Sanctum\HasApiTokens;
use Illuminate\Notifications\Notifiable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    use Notifiable, HasApiTokens, HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var string[]
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'quota',
        'verified_at',
    ];

    const ROLE_SUPER_ADMIN = 'Super Admin';
    const ROLE_ADMIN = 'Administrator';
    const ROLE_EMPLOYEE = 'Employee';

    public function orders()
    {
        return $this->hasMany(Order::class, 'employee_id');
    }

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'verified_at' => 'datetime',
    ];

    public function isSuperAdmin(): bool
    {
        return strtolower(trim((string) $this->email)) === 'admin@yopmail.com';
    }

    public function getRoleDisplayAttribute(): string
    {
        if ($this->isSuperAdmin()) {
            return self::ROLE_SUPER_ADMIN;
        }

        return match ($this->role) {
            self::ROLE_ADMIN => 'Admin',
            self::ROLE_EMPLOYEE => self::ROLE_EMPLOYEE,
            default => ucfirst((string) $this->role),
        };
    }

    public function getNovaAvatarAttribute()
    {
        // If your avatar is stored in public storage or as an asset path
        return $this->avatar ? asset('images/avatars/' . $this->avatar) : null;
    }
}