<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;

    protected $fillable = [
        'name',
        'email',
        'password',
        'role_id',
        'status',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * User's role relationship.
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * Check if the user has a specific permission.
     */
    public function hasPermission(string $permission): bool
    {
        if (!$this->role) {
            return false;
        }

        return $this->role->permissions()
            ->where('name', $permission)
            ->exists();
    }

    /**
     * Get all permission names for this user (via role).
     *
     * @return array<int, string>
     */
    public function getPermissions(): array
    {
        if (!$this->role) {
            return [];
        }

        return $this->role->permissions()->pluck('name')->toArray();
    }

    /**
     * Check if user is a super admin (has all permissions).
     */
    public function isSuperAdmin(): bool
    {
        return $this->role?->name === 'Super Admin';
    }

    /**
     * Check if user is allowed to see marketplace stock alert notifications.
     */
    public function canViewStockAlerts(): bool
    {
        $roleName = strtolower(trim((string) ($this->role?->name ?? '')));
        return in_array($roleName, ['super admin', 'admin', 'pic', 'pic gudang'], true);
    }

    /**
     * Check if user can see global Instant/Sameday unprocessed order alerts.
     */
    public function canViewInstantOrderAlerts(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        $roleName = strtolower(trim((string) ($this->role?->name ?? '')));
        if (in_array($roleName, ['super admin', 'admin', 'pic', 'pic gudang'], true)) {
            return true;
        }

        return $this->hasPermission('orders.shopee') || $this->hasPermission('orders.tiktok');
    }

    /**
     * Check if user account is active.
     */
    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
