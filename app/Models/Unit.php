<?php

namespace App\Models;

use Database\Factories\Api\UnitFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

// use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Unit extends Model
{
    /** @use HasFactory<UnitFactory> */
    use HasFactory;

    protected $table = 'units';

    const TYPE_APARTMENT = 1;

    const TYPE_PARKING = 2;

    const TYPE_DEPOSIT = 3;

    const TYPE_LAUNDRY = 4;

    public $appends = ['inter_number', 'pending_amount_quota', 'type_label', 'rent_type_label'];

    protected $fillable = [
        'number',
        'type',
        'tenant_pays_quota',
        'address',
        'block',
        'area',
        'description',
        'code_pay',
        'floor',
        'user_id',
        'participation_percentage',
        'rent_type',
        'is_for_test'
    ];

    public function getInterNumberAttribute()
    {
        return intval(substr($this->number, 4));
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function availableOwner()
    {
        return $this->belongsTo(User::class, 'user_id', 'id')->where('id', '>', 10);
    }

    public function peoples()
    {
        return $this->hasMany(UnitTenant::class, 'unit_id', 'id');
    }

    public function activeTenantPivot()
    {
        return $this->peoples()
            ->where('type', Rol::INQUILINO)
            ->whereHas('user', fn ($q) => $q->where('status', '!=', 3)->whereNull('deleted_at'))
            ->first();
    }

    public function getActiveTenantPivotAttribute()
    {
        return $this->activeTenantPivot()?->load('user');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    public function visits()
    {
        return $this->hasMany(Visit::class, 'unit_id', 'id');
    }

    public function quotas()
    {
        return $this->hasMany(Quota::class, 'unit_id');
    }

    public function pendingQuotas()
    {
        return $this->hasMany(Quota::class, 'unit_id')->where('status', '=', 1);
    }

    public function dueQuotas()
    {
        return $this->hasMany(Quota::class, 'unit_id')->overdueOrPendingOlderThan(2);
    }

    public function getTypeLabelAttribute()
    {
        $types = [
            '',
            'Unidad',
            'Estacionamiento',
            'Deposito',
            'Lavandería',
        ];

        return $types[$this->type ?? 1];
    }

    public function getRentTypeLabelAttribute()
    {
        $types = [
            '-',
            'Propietario',
            'Inquilino',
            'Airbnb',
        ];

        return $types[$this->rent_type ?? 0];
    }

    protected function pendingAmountQuota(): Attribute
    {
        return Attribute::make(
            get: fn () => (float) $this->dueQuotas->sum('amount')
        );
    }

    public function waterReadings()
    {
        return $this->hasMany(WaterReading::class, 'unit_id');
    }
}
