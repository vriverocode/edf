<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class UnitTenant extends Model
{
    protected $table = 'unit_tenants';

    protected $fillable = ['user_id', 'unit_id', 'type', 'created_by'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function quotas(): HasMany
    {
        return $this->hasMany(Quota::class, 'unit_tenant_id');
    }
}
