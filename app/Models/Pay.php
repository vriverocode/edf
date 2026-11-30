<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Pay extends Model
{
    //
    use SoftDeletes;

    protected $fillable = [
        'user_id',
        'booking_id',
        'quota_id',
        'expense_id',
        'consolidated_ids',
        'type',
        'amount',
        'commission_amount',
        'overpayment_amount',
        'credit_applied',
        'vaucher',
        'change_description',
        'reference',
        'pay_date',
        'pay_id',
        'pay_method',
        'status',
    ];

    public function getNetAmountAttribute(): float
    {
        return round((float) $this->amount - (float) $this->commission_amount, 2);
    }

    protected $casts = [
        'consolidated_ids' => 'array',
        'credit_applied' => 'float',
        'overpayment_amount' => 'float',
    ];

    public $appends = ['status_label', 'status_color', 'status_icon', 'title_pay'];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'booking_id', 'id');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    public function quotas(): BelongsToMany
    {
        return $this->belongsToMany(Quota::class, 'pay_quota');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function payMethod(): BelongsTo
    {
        return $this->belongsTo(PayMethod::class, 'pay_method');
    }

    public function financialTransaction(): HasOne
    {
        return $this->hasOne(Transaction::class);
    }

    public function refunds()
    {
        return $this->hasMany(Refund::class);
    }

    /**
     * IDs de cuotas de este pago.
     * Orden: snapshot JSON → pivote pay_quota → quota_id legacy.
     */
    public function consolidatedQuotaIds(): array
    {
        $ids = $this->consolidated_ids;
        if (is_array($ids) && $ids !== []) {
            return array_values(array_unique(array_map('intval', $ids)));
        }

        if ($this->relationLoaded('quotas') && $this->quotas->isNotEmpty()) {
            return $this->quotas
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
        }

        $pivotIds = $this->quotas()->pluck('quotas.id');
        if ($pivotIds->isNotEmpty()) {
            return $pivotIds
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
        }

        return $this->quota_id ? [(int) $this->quota_id] : [];
    }

    public function getStatusLabelAttribute()
    {
        $status = [
            'Cancelado',
            'Pendiente de aprob.',
            'Exitoso',
            'Rechazado',
            'Reembolsado parcialmente',
            'Reembolsado',
            'Pendiente por devolución',
        ];

        return $status[$this->status] ?? '—';
    }

    public function getTitlePayAttribute()
    {
        $payMethod = [
            '',
            'Pago de Cuota',
            'Pago de Reserva',
            'Pago de Gasto',
        ];

        return $payMethod[$this->type] ?? '—';
    }

    public function getStatusColorAttribute()
    {
        $status = [
            'negative',
            'warning',
            'positive',
            'negative',
            'orange-8',
            'orange-8',
        ];

        return $status[$this->status] ?? 'grey';
    }

    public function getStatusIconAttribute()
    {
        $status = [
            'eva-close-outline',
            'eva-alert-circle-outline',
            'eva-checkmark-outline',
            'eva-slash-outline',
            'eva-undo-outline',
            'eva-undo-outline',
        ];

        return $status[$this->status] ?? 'eva-question-mark-outline';
    }
}
