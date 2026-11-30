<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

class Quota extends Model
{
    use SoftDeletes;

    protected $casts = [
        'amount' => 'float',
        'maintenance_amount' => 'float',
        'water_amount' => 'float',
        'extra_amount' => 'float',
    ];

    protected $fillable = [
        'unit_id',
        'unit_tenant_id',
        'water_reading_id',
        'maintenance_amount',
        'water_amount',
        'extra_amount',
        'amount',
        'number',
        'month',
        'year',
        'due_date',
        'type',
        'description',
        'status',
    ];

    public $appends = ['status_label', 'status_color', 'status_icon', 'month_label'];

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id', 'id');
    }

    public function responsiblePivot(): BelongsTo
    {
        return $this->belongsTo(UnitTenant::class, 'unit_tenant_id');
    }

    public function pays(): BelongsToMany
    {
        return $this->belongsToMany(Pay::class, 'pay_quota');
    }

    public function unitCharges(): BelongsToMany
    {
        return $this->belongsToMany(UnitCharge::class, 'charge_quota')->withPivot('installment_number');
    }

    public function multas(): BelongsToMany
    {
        return $this->belongsToMany(Multa::class, 'multa_quota')->withPivot('installment_number');
    }

    public function waterReading(): BelongsTo
    {
        return $this->belongsTo(WaterReading::class, 'water_reading_id', 'id');
    }

    public function isTenantResponsible(): bool
    {
        return $this->unit_tenant_id !== null;
    }

    public function scopeForMonthYear(Builder $query, int $month, int $year): Builder
    {
        return $query
            ->where('month', $month)
            ->where('year', $year);
    }

    /**
     * Cuotas que el usuario puede ver: unidades que posee, unidades donde es
     * responsable del pago (unit_tenant_id) y unidades donde tiene el
     * pivote de inquilino con tenant_pays_quota activo.
     *
     * Vive en el modelo para que QuotaController y PayController compartan una
     * sola definicion de "mis cuotas".
     */
    public function scopeVisibleToUser(Builder $query, int $userId): Builder
    {
        return $query->where(function (Builder $queryBuilder) use ($userId) {
            $queryBuilder->whereHas('unit', fn (Builder $builder) => $builder->where('user_id', $userId))
                ->orWhereHas('responsiblePivot', fn (Builder $builder) => $builder->where('user_id', $userId))
                ->orWhereHas('unit.peoples', fn (Builder $builder) => $builder
                    ->where('user_id', $userId)
                    ->where('type', Rol::INQUILINO)
                    ->where('units.tenant_pays_quota', true));
        });
    }

    /**
     * Deuda viva: pendiente de pago (1), pendiente de aprobacion (2) y vencida
     * (4). El status 2 cuenta como deuda porque el dinero aun no esta saldado; el
     * 4 es el mismo caso pero con mas de dos meses de mora, y aparece en el
     * reporte de morosos (ReportController::delinquents).
     */
    public function scopeOutstanding(Builder $query): Builder
    {
        return $query->whereIn('status', [1, 2, 4]);
    }

    /**
     * Solo cuotas mensuales (1-12). Las filas month = 0 son cargos anuales
     * ("Cuota Periodo 2025") importados desde Excel y no participan en el orden
     * de meses.
     */
    public function scopeMonthly(Builder $query): Builder
    {
        return $query->whereBetween('month', [1, 12]);
    }

    public function isMonthly(): bool
    {
        return (int) $this->month >= 1 && (int) $this->month <= 12;
    }

    /**
     * Etiqueta legible del periodo para mensajes de error ylistados.
     */
    public function periodLabel(): string
    {
        $year = $this->year ?: ($this->due_date ? Carbon::parse($this->due_date)->year : null);

        if (! $this->isMonthly()) {
            return $year ? 'Cuota Periodo '.$year : 'Cuota Periodo';
        }

        $months = [
            1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio',
            'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre',
        ];

        $month = $months[(int) $this->month] ?? 'Mes '.$this->month;

        return $year ? "$month $year" : $month;
    }

    public static function areCurrentCalendarMonth(Collection $quotas): bool
    {
        if ($quotas->isEmpty()) {
            return false;
        }

        $now = Carbon::now();

        return $quotas->every(function ($quota) use ($now) {
            if ((int) $quota->month !== (int) $now->month) {
                return false;
            }

            $year = $quota->year;
            if ($year !== null && $year !== '' && (int) $year !== (int) $now->year) {
                return false;
            }

            return true;
        });
    }

    public static function resolvePeriod(Collection $quotas): ?array
    {
        if ($quotas->isEmpty()) {
            return null;
        }

        $months = $quotas->map(fn ($q) => (int) $q->month)->unique()->values();
        if ($months->count() !== 1) {
            return null;
        }

        $years = $quotas->map(fn (Quota $q) => $q->resolvedYear())->unique()->values();

        if ($years->count() !== 1) {
            return null;
        }

        return ['month' => $months->first(), 'year' => $years->first()];
    }

    /**
     * Año de la cuota: columna year, o year de due_date, o el actual.
     */
    public function resolvedYear(): int
    {
        if ($this->year !== null && $this->year !== '') {
            return (int) $this->year;
        }
        if ($this->due_date) {
            return (int) Carbon::parse($this->due_date)->year;
        }

        return (int) Carbon::now()->year;
    }

    /**
     * Periodos distintos (mes/año) de las cuotas mensuales del set, en orden
     * ascendente.
     *
     * Multi-mes: cada saldo a favor solo descuenta cuotas de su propio
     * periodo (misma regla que CreditService::getBalanceForPendingQuotas),
     * así que el pago puede tocar créditos de junio, julio y octubre a la vez.
     */
    public static function resolveCreditPeriods(Collection $quotas): array
    {
        $periods = $quotas
            ->filter(fn (Quota $quota) => $quota->isMonthly())
            ->map(fn (Quota $quota) => [
                'month' => (int) $quota->month,
                'year' => $quota->resolvedYear(),
            ])
            ->unique(fn (array $period) => $period['year'] * 100 + $period['month'])
            ->values()
            ->all();

        usort(
            $periods,
            fn (array $a, array $b) => ($a['year'] * 100 + $a['month']) <=> ($b['year'] * 100 + $b['month'])
        );

        return $periods;
    }

    /**
     * Suma de los montos del set de cuotas.
     */
    public static function sumAmounts(Collection $quotas): float
    {
        return round((float) $quotas->sum('amount'), 2);
    }

    public static function isOpenPeriod(int $month, int $year, array $deptIds = []): bool
    {
        $now = Carbon::now();
        $currentMonth = (int) $now->month;
        $currentYear = (int) $now->year;

        if ($month === $currentMonth && $year === $currentYear) {
            return true;
        }

        $prev = $now->copy()->subMonthNoOverflow();
        if ($month !== (int) $prev->month || $year !== (int) $prev->year) {
            return false;
        }

        $base = fn () => static::query()
            ->when(! empty($deptIds), fn ($q) => $q->whereIn('unit_id', $deptIds));

        $hasByYear = $base()
            ->where('month', $currentMonth)
            ->where('year', $currentYear)
            ->exists();

        if ($hasByYear) {
            return false;
        }

        return ! $base()
            ->whereMonth('due_date', $currentMonth)
            ->whereYear('due_date', $currentYear)
            ->exists();
    }

    public static function areApplicableForCredit(Collection $quotas): bool
    {
        $period = static::resolvePeriod($quotas);
        if (! $period) {
            return false;
        }

        $deptIds = $quotas->pluck('unit_id')->filter()->unique()->values()->all();

        return static::isOpenPeriod($period['month'], $period['year'], $deptIds);
    }

    public static function baseAdminQuery(): Builder
    {
        return static::query()
            ->with([
                'pays' => function ($query) {
                    $query->where('status', '!=', 0)
                        ->orderByRaw('FIELD(pays.status, 1, 2, 6, 5, 4, 3)')
                        ->orderByDesc('pay_date');
                },
                'unit.owner',
                'responsiblePivot.user',
            ])
            ->orderBy('created_at', 'desc');
    }

    public static function aggregateMonthlySummary(Collection $quotas): array
    {
        $ownerIds = $quotas
            ->pluck('unit.user_id')
            ->filter()
            ->unique();

        $totalAmount = (float) $quotas->sum('amount');
        $totalPaid = (float) $quotas->where('status', 3)->sum('amount');
        $totalPending = (float) $quotas->whereIn('status', [1, 2])->sum('amount');

        return [
            'total_amount' => round($totalAmount, 2),
            'total_paid' => round($totalPaid, 2),
            'total_pending' => round($totalPending, 2),
            'units_count' => $quotas->count(),
            'owners_count' => $ownerIds->count(),
        ];
    }

    public static function countPendingQuotaPaymentsForMonth(int $month, int $year, array $unitIds = []): int
    {
        return Pay::query()
            ->where('type', 1)
            ->where('status', 1)
            ->whereHas('quotas', function (Builder $query) use ($month, $year, $unitIds) {
                $query->forMonthYear($month, $year);
                if ($unitIds) {
                    $query->whereIn('unit_id', $unitIds);
                }
            })
            ->count();
    }

    public function scopeOverdueOrPendingOlderThan(Builder $query, int $months): Builder
    {
        return $query->whereIn('status', [1, 4])
            ->where('amount', '>', 0)
            ->where('due_date', '<=', self::oldDebtCutoff($months));
    }

    /**
     * Cuotas impagas cuya fecha de vencimiento ya paso. No exige ningun
     * umbral de mora: basta con que la cuota este vencida, es decir que su
     * due_date sea anterior a hoy (el dia del vencimiento aun no cuenta).
     * Se usa para el bloqueo de reservas.
     */
    public function scopePastDue(Builder $query): Builder
    {
        return $query->whereIn('status', [1, 4])
            ->where('amount', '>', 0)
            ->where('due_date', '<', Carbon::today()->toDateString());
    }

    public static function oldDebtCutoff(int $months): Carbon
    {
        return Carbon::now()->subMonthsNoOverflow($months)->endOfMonth();
    }

    /**
     * Cantidad de meses distintos (YYYY-MM segun due_date) que abarcan las
     * cuotas dadas. Se usa para la regla de morosidad: un usuario es moroso
     * cuando debe cuotas vencidas en 2 o mas meses distintos.
     */
    public static function distinctPeriodsCount(Collection $quotas): int
    {
        return $quotas
            ->map(fn ($quota) => $quota->due_date
                ? Carbon::parse($quota->due_date)->format('Y-m')
                : null)
            ->filter()
            ->unique()
            ->count();
    }

    /**
     * True si la coleccion de cuotas impagas califica al responsable como
     * moroso: 2 o mas meses distintos vencidos.
     */
    public static function hasMorosoDebt(Collection $quotas): bool
    {
        return self::distinctPeriodsCount($quotas) >= 2;
    }

    public static function groupConsolidatedByMonth(Collection $quotas): Collection
    {
        return $quotas
            ->groupBy(function ($quota) {
                $year = $quota->due_date
                    ? Carbon::parse($quota->due_date)->year
                    : now()->year;
                $tenantPays = $quota->unit->tenant_pays_quota ?? false;

                return $quota->month.'_'.$year.($tenantPays ? '_tenant' : '');
            })
            ->map(function ($group) {
                $firstQuota = $group->first();
                $owner = $firstQuota->unit->owner ?? null;

                if ($group->contains(fn ($q) => (int) $q->status === 1)) {
                    $status = 1;
                } elseif ($group->contains(fn ($q) => (int) $q->status === 2)) {
                    $status = 2;
                } elseif ($group->contains(fn ($q) => (int) $q->status === 3)) {
                    $status = 3;
                } else {
                    $status = 0;
                }

                $details = $group->values()->all();

                usort($details, function ($a, $b) {
                    $typeA = $a['unit']['type'] ?? 0;
                    $typeB = $b['unit']['type'] ?? 0;
                    if ($typeA !== $typeB) {
                        return $typeA <=> $typeB;
                    }

                    return ($a['unit']['inter_number'] ?? 0) <=> ($b['unit']['inter_number'] ?? 0);
                });

                foreach ($details as &$detail) {
                    if (isset($detail['responsible_pivot']) && $detail['responsible_pivot']?->user) {
                        $detail['responsible_name'] = $detail['responsible_pivot']['user']['name'];
                        $detail['responsible_id'] = $detail['responsible_pivot']['user']['id'];
                    }
                }

                return [
                    'id' => 'month-'.$firstQuota->month.'_'.$firstQuota->due_date,
                    'month' => $firstQuota->month,
                    'due_date' => $firstQuota->due_date,
                    'description' => 'Cuota Consolidada ('.$group->count().' unidades asignadas)',
                    'owner_name' => $owner ? $owner->name : 'Desconocido',
                    'owner_id' => $owner?->id,
                    'unit_number' => $firstQuota->unit->number ?? '',
                    'maintenance_amount' => $group->sum('maintenance_amount'),
                    'water_amount' => $group->sum('water_amount'),
                    'amount' => $group->sum('amount'),
                    'status' => $status,
                    'created_at' => $firstQuota->created_at,
                    'details' => $details,
                ];
            })
            ->sortByDesc(function ($group) {
                $year = $group['due_date']
                    ? Carbon::parse($group['due_date'])->year
                    : now()->year;

                return $year * 100 + $group['month'];
            })
            ->values();
    }

    public static function groupConsolidatedByOwner(Collection $quotas): Collection
    {
        return $quotas
            ->groupBy(function ($quota) {
                $tenantPays = $quota->unit->tenant_pays_quota ?? false;
                $responsibleId = $tenantPays
                    ? ($quota->responsiblePivot->user->id ?? null)
                    : ($quota->unit->user_id ?? null);
                $year = $quota->due_date
                    ? Carbon::parse($quota->due_date)->year
                    : now()->year;

                return ($responsibleId ?? 'unknown').'_'.$quota->month.'_'.$year;
            })
            ->map(function ($group) {
                $firstQuota = $group->first();
                $owner = $firstQuota->unit->owner ?? null;
                $tenantPays = $firstQuota->unit->tenant_pays_quota ?? false;
                $responsibleUser = $tenantPays
                    ? ($firstQuota->responsiblePivot->user ?? null)
                    : $owner;
                $pay = $firstQuota->pays->first();
                $payId = $pay?->id;
                $payStatus = $pay !== null ? (int) $pay->status : null;

                if ($group->contains(fn ($q) => (int) $q->status === 1)) {
                    $status = 1;
                } elseif ($group->contains(fn ($q) => (int) $q->status === 2)) {
                    $status = 2;
                } elseif ($group->contains(fn ($q) => (int) $q->status === 3)) {
                    $status = 3;
                } else {
                    $status = 0;
                }

                $details = $group->values()->all();

                usort($details, function ($a, $b) {
                    $typeA = $a['unit']['type'] ?? 0;
                    $typeB = $b['unit']['type'] ?? 0;
                    if ($typeA !== $typeB) {
                        return $typeA <=> $typeB;
                    }

                    return ($a['unit']['inter_number'] ?? 0) <=> ($b['unit']['inter_number'] ?? 0);
                });

                foreach ($details as &$detail) {
                    if (isset($detail['responsible_pivot']) && $detail['responsible_pivot']?->user) {
                        $detail['responsible_name'] = $detail['responsible_pivot']['user']['name'];
                        $detail['responsible_id'] = $detail['responsible_pivot']['user']['id'];
                    }
                }

                $detailNumbers = collect($details)
                    ->map(fn ($d) => $d['unit']['number'] ?? null)
                    ->filter()
                    ->unique()
                    ->values();

                $typeOneDetail = collect($details)->first(
                    fn ($d) => (int) ($d['unit']['type'] ?? 0) === 1
                );
                $hasTypeOne = $typeOneDetail !== null;
                $sortInterNumber = (int) ($typeOneDetail['unit']['inter_number']
                    ?? $firstQuota->unit->inter_number
                    ?? 0);

                return [
                    'id' => 'group-'.$group->pluck('id')->join('-'),
                    'month' => $firstQuota->month,
                    'due_date' => $firstQuota->due_date,
                    'description' => 'Cuota Consolidada ('.$group->count().' unidades asignadas)',
                    'responsible_name' => $responsibleUser ? $responsibleUser->name : 'Desconocido',
                    'responsible_id' => $responsibleUser?->id,
                    'owner_name' => $owner ? $owner->name : 'Desconocido',
                    'owner_id' => $owner?->id,
                    'unit_number' => $detailNumbers->isNotEmpty() ? $detailNumbers->implode(' - ') : ($firstQuota->unit->number ?? ''),
                    'unit_inter_number' => $sortInterNumber,
                    'has_type_one' => $hasTypeOne,
                    'maintenance_amount' => $group->sum('maintenance_amount'),
                    'water_amount' => $group->sum('water_amount'),
                    'amount' => $group->sum('amount'),
                    'status' => $status,
                    'pay' => $payId,
                    'pay_id' => $payId,
                    'pay_status' => $payStatus,
                    'pending_validation' => $payStatus === 1,
                    'details' => $details,
                ];
            })
            ->sort(function ($a, $b) {
                $hasTypeOne = ((bool) ($b['has_type_one'] ?? false)) <=> ((bool) ($a['has_type_one'] ?? false));
                if ($hasTypeOne !== 0) {
                    return $hasTypeOne;
                }

                return ((int) ($a['unit_inter_number'] ?? 0)) <=> ((int) ($b['unit_inter_number'] ?? 0));
            })
            ->values();
    }

    public function getStatusLabelAttribute()
    {
        $statusLabels = [
            'Cancelada',
            'Pago pendiente',
            'Pendiente de aprob.',
            'Pagada',
            'Vencida.',
        ];

        return $statusLabels[$this->status] ?? '—';
    }

    public function getMonthLabelAttribute()
    {
        $months = [
            '',
            'Enero',
            'Febrero',
            'Marzo',
            'Abril',
            'Mayo',
            'Junio',
            'Julio',
            'Agosto',
            'Septiembre',
            'Octubre',
            'Noviembre',
            'Diciembre',
        ];

        return $months[$this->month] ?? '';
    }

    public function getStatusColorAttribute()
    {
        $color = [
            'negative',
            'warning',
            'warning',
            'positive',
        ];

        return $color[$this->status] ?? 'grey';
    }

    public function getStatusIconAttribute()
    {
        $status = [
            'eva-close-outline',
            'eva-alert-circle-outline',
            'eva-alert-circle-outline',
            'eva-checkmark-outline',
        ];

        return $status[$this->status] ?? 'eva-question-mark-outline';
    }
}
