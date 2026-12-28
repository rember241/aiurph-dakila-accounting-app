<?php

namespace Modules\Users\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tenant extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'tenants';

    // The session reader can still encounter a historical logo timestamp.
    protected $casts = ['logo_updated_at' => 'datetime'];

    protected $fillable = [
        'name', 'display_name', 'slug', 'status', 'timezone', 'email', 'phone', 'address', 'owner_user_id',
    ];

    // Existing installations can contain archived columns. Never serialize them implicitly.
    protected $visible = [
        'id', 'name', 'display_name', 'slug', 'status', 'timezone', 'email', 'phone', 'address',
        'owner_user_id', 'created_at', 'updated_at',
    ];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(TenantMembership::class, 'tenant_id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'tenant_memberships', 'tenant_id', 'user_id')
            ->withPivot(['id', 'status', 'invited_by_user_id', 'joined_at'])
            ->withTimestamps();
    }

    public function roles(): HasMany
    {
        return $this->hasMany(Role::class, 'tenant_id');
    }

    public function orgUnits(): HasMany
    {
        return $this->hasMany(OrgUnit::class, 'company_id');
    }
}
