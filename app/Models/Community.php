<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Community extends Model
{
    protected $fillable = [
        'name',
        'invitation_code',
        'type',
        'city',
        'state',
        'address',
        'logo_url',
        'currency_id',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'type' => 'integer',
            'status' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Community $community) {
            if (blank($community->invitation_code)) {
                $community->invitation_code = self::generateInvitationCode();
            }
        });
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function isActive(): bool
    {
        return (int) $this->status === 1;
    }

    public static function findByInvitationCode(string $code): ?self
    {
        return static::query()
            ->where('invitation_code', Str::upper(trim($code)))
            ->first();
    }

    public static function generateInvitationCode(): string
    {
        do {
            $code = Str::upper(Str::random(8));
        } while (static::query()->where('invitation_code', $code)->exists());

        return $code;
    }
}
