<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;

use App\Enums\RegistrationStatus;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens;

    use HasFactory;
    use Notifiable;
    use SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'username',
        'phone',
        'dni',
        'password',
        'status',
        'device_token',
        'rol_id',
        'community_id',
        'register_status',
        'active_time',
        'end_time',
        'parentesco',
        'is_first_time',
    ];

    public $appends = ['status_label', 'formatted_units'];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'register_status' => RegistrationStatus::class,
        ];
    }

    public function getStatusLabelAttribute()
    {
        $status = [
            '---',
            'Pagos al día',
            'Moroso',
            'Inactivo',
        ];

        return $status[$this->status] ?? $this->status;
    }

    public function apartmentUnits()
    {
        return $this->hasMany(Unit::class)->where('type', Unit::TYPE_APARTMENT);
    }

    public function parkingLots()
    {
        return $this->hasMany(Unit::class)->where('type', Unit::TYPE_PARKING);
    }

    public function deposits()
    {
        return $this->hasMany(Unit::class)->where('type', Unit::TYPE_DEPOSIT);
    }

    public function units()
    {
        return $this->hasMany(Unit::class);
    }

    public function unitsWithoutTest()
    {
        return $this->hasMany(Unit::class)->where('is_for_test', 0);
    }

    public function quotas()
    {
        return $this->hasManyThrough(Quota::class, Unit::class, 'user_id', 'unit_id');
    }

    public function unitTenants()
    {
        return $this->hasMany(UnitTenant::class)->withTimestamps();
    }

    public function unitTenantsOwner()
    {
        return $this->hasMany(UnitTenant::class)->where('type', Rol::PROPIETARIO);
    }

    public function unitTenantsInquilino()
    {
        return $this->hasMany(UnitTenant::class)->where('type', Rol::INQUILINO);
    }

    public function notices()
    {
        return $this->hasMany(Notice::class)->where('type', 1);
    }

    public function announces()
    {
        return $this->hasMany(Notice::class)->where('type', 2);
    }

    public function rol()
    {
        return $this->belongsTo(Rol::class);
    }

    public function community(): BelongsTo
    {
        return $this->belongsTo(Community::class);
    }

    public function activationTokens(): HasMany
    {
        return $this->hasMany(AccountActivationToken::class);
    }

    public function isRegistrationActive(): bool
    {
        return $this->register_status === RegistrationStatus::Active;
    }

    public function routeNotificationForFcm()
    {
        return $this->device_token;
    }

    public function getFormattedUnitsAttribute()
    {
        // Cargamos la relación si no está cargada para evitar consultas duplicadas (N+1)
        return $this->units->pluck('number')->implode(', ');
    }

    public function airbnbTenant()
    {
        return $this->hasOne(UnitTenant::class, 'user_id', 'id')->where('type', 5); // 5 corresponds to Rol::AIRBNB
    }

    public function availableComunAreas(): BelongsToMany
    {
        return $this->belongsToMany(ComunArea::class, 'user_comun_areas')
            ->withPivot('created_by')
            ->withTimestamps();
    }

    public function bankAccounts()
    {
        return $this->hasMany(BankAccount::class);
    }
}
