<?php

namespace App\Services;

use App\Models\CreditBalance;
use App\Models\CreditTransaction;
use App\Models\Departament;
use App\Models\Pay;
use App\Models\Quota;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class CreditService
{
    public function getBalance(Departament $dept, ?int $month = null, ?int $year = null): float
    {
        return $this->getBalanceForDepartments([$dept->id], $month, $year)['total'];
    }

    public function getBalanceForDepartments(array $deptIds, ?int $month = null, ?int $year = null): array
    {
        if (empty($deptIds)) {
            return ['total' => 0.0, 'detail' => [], 'items' => collect()];
        }

        $query = CreditBalance::whereIn('departament_id', $deptIds)->where('balance', '>', 0);

        // Filtro por periodo: un saldo solo es elegible en su mes/año exacto.
        if ($month !== null) {
            $effectiveYear = $year ?? (int) Carbon::now()->year;
            $query->where('applicable_month', $month)
                ->where(function ($q) use ($effectiveYear) {
                    $q->whereNull('applicable_year')
                        ->orWhere('applicable_year', $effectiveYear);
                });
        }

        $balances = $query->get();
        $total = round((float) $balances->sum('balance'), 2);

        $detail = $balances->groupBy('departament_id')
            ->map(fn ($rows) => round((float) $rows->sum('balance'), 2))
            ->map(fn ($v) => (float) $v)
            ->toArray();

        // Incluir depts sin saldo en 0 para no romper consumers
        foreach ($deptIds as $id) {
            if (! array_key_exists($id, $detail)) {
                $detail[$id] = 0.0;
            }
        }

        $items = $balances->map(fn ($b) => [
            'departament_id' => (int) $b->departament_id,
            'balance' => (float) $b->balance,
            'applicable_month' => (int) $b->applicable_month,
            'applicable_year' => $b->applicable_year !== null ? (int) $b->applicable_year : null,
        ])->values();

        return ['total' => $total, 'detail' => $detail, 'items' => $items];
    }

    /**
     * Saldo a favor aplicable a las cuotas pendientes (status 1) de los
     * departamentos dados: por cada periodo (mes/año) con cuotas pendientes
     * se suman los créditos elegibles de ese periodo entre los departamentos
     * indicados, con tope igual a la suma de las cuotas pendientes de ese periodo.
     */
    public function getBalanceForPendingQuotas(array $deptIds): float
    {
        if (empty($deptIds)) {
            return 0.0;
        }

        $pending = Quota::whereIn('departament_id', $deptIds)
            ->where('status', 1)
            ->whereNotNull('month')
            ->get(['departament_id', 'month', 'year', 'due_date', 'amount']);

        if ($pending->isEmpty()) {
            return 0.0;
        }

        $pendingByPeriod = [];
        foreach ($pending as $quota) {
            if (! $quota->isMonthly()) {
                continue;
            }
            $periodKey = (int) $quota->month.'|'.$quota->resolvedYear();
            $pendingByPeriod[$periodKey] = round(($pendingByPeriod[$periodKey] ?? 0.0) + (float) $quota->amount, 2);
        }

        if ($pendingByPeriod === []) {
            return 0.0;
        }

        $balances = CreditBalance::whereIn('departament_id', $deptIds)
            ->where('balance', '>', 0)
            ->get();

        $total = 0.0;
        foreach ($pendingByPeriod as $periodKey => $periodAmount) {
            [$month, $year] = array_map('intval', explode('|', $periodKey));
            $applicable = (float) $balances
                ->filter(function (CreditBalance $balance) use ($month, $year) {
                    return (int) $balance->applicable_month === $month
                        && ($balance->applicable_year === null || (int) $balance->applicable_year === $year);
                })
                ->sum('balance');

            $total += min($applicable, $periodAmount);
        }

        return round($total, 2);
    }

    /**
     * Primer mes calendario posterior a $fromDate que NO tenga cuota creada
     * para el departamento. Ej.: pago 15/09 → candidate Oct; si Oct ya tiene
     * cuota → Nov, y así sucesivamente (máx. 24 meses de búsqueda).
     *
     * @param  \DateTimeInterface|string  $fromDate  fecha del pago (día de pago)
     * @return array{0: int, 1: int} [month, year]
     */
    public function nextMonthWithoutQuota(Departament $dept, $fromDate): array
    {
        $cursor = Carbon::parse($fromDate ?? now())->startOfMonth()->addMonth();

        for ($i = 0; $i < 24; $i++) {
            $exists = Quota::where('departament_id', $dept->id)
                ->where('month', $cursor->month)
                ->where(function ($q) use ($cursor) {
                    $q->where('year', $cursor->year)
                        ->orWhereNull('year');
                })
                ->exists();

            if (! $exists) {
                return [(int) $cursor->month, (int) $cursor->year];
            }

            $cursor->addMonth();
        }

        return [(int) $cursor->month, (int) $cursor->year];
    }

    public function createCredit(Departament $dept, float $amount, Pay $pay, int $month, int $year): CreditBalance
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('El monto del crédito debe ser mayor a 0.');
        }

        if ($month < 1 || $month > 12) {
            throw new \InvalidArgumentException('El mes de aplicación debe estar entre 1 y 12.');
        }

        $creditBalance = CreditBalance::firstOrCreate(
            [
                'departament_id' => $dept->id,
                'applicable_month' => (int) $month,
                'applicable_year' => (int) $year,
            ],
            ['balance' => 0]
        );

        $newBalance = round((float) $creditBalance->balance + $amount, 2);
        $creditBalance->update(['balance' => $newBalance]);

        CreditTransaction::create([
            'departament_id' => $dept->id,
            'type' => CreditTransaction::TYPE_CREATED,
            'amount' => round($amount, 2),
            'balance_after' => $newBalance,
            'pay_id' => $pay->id,
            'description' => "Crédito por sobrepago en pago #{$pay->pay_id}",
            'created_at' => now(),
        ]);

        return $creditBalance;
    }

    public function applyCredit(Departament $dept, Quota $quota, Pay $pay, ?float $amount = null): float
    {
        $month = (int) $quota->month;
        $year = (int) ($quota->year ?? Carbon::parse($quota->due_date)->year ?? Carbon::now()->year);
        $eligible = $this->eligibleBalancesFor([$dept->id], $month, $year);

        if ($eligible->isEmpty()) {
            return 0.0;
        }

        $quotaAmount = (float) $quota->amount;
        $appliedTotal = 0.0;
        $remaining = $amount !== null
            ? round(min((float) $amount, $quotaAmount), 2)
            : round($quotaAmount, 2);

        foreach ($eligible as $creditBalance) {
            if ($remaining <= 0) {
                break;
            }

            $available = (float) $creditBalance->balance;
            if ($available <= 0) {
                continue;
            }

            $applied = round(min($remaining, $available), 2);
            if ($applied <= 0) {
                continue;
            }

            $newBalance = round($available - $applied, 2);
            $creditBalance->update(['balance' => $newBalance]);

            CreditTransaction::create([
                'departament_id' => $dept->id,
                'type' => CreditTransaction::TYPE_APPLIED,
                'amount' => $applied,
                'balance_after' => $newBalance,
                'pay_id' => $pay->id,
                'quota_id' => $quota->id,
                'description' => "Crédito aplicado a cuota #{$quota->id} del pago #{$pay->pay_id}",
                'created_at' => now(),
            ]);

            $appliedTotal = round($appliedTotal + $applied, 2);
            $remaining = round($remaining - $applied, 2);
        }

        return $appliedTotal;
    }

    public function wasAppliedToPay(Pay $pay): bool
    {
        return CreditTransaction::query()
            ->where('pay_id', $pay->id)
            ->where('type', CreditTransaction::TYPE_APPLIED)
            ->exists();
    }

    /**
     * Departamentos cuyos saldos a favor son elegibles para cubrir un set de
     * cuotas: los departamentos presentes en las cuotas y, si el usuario está
     * pagando cuotas de sus unidades propias, también sus demás unidades propias
     * (sin inquilino pagador).
     */
    public function creditDeptIdsForQuotas(Collection $quotas, ?User $user = null): array
    {
        $quotaDeptIds = $quotas->pluck('departament_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($user === null || $quotaDeptIds === []) {
            return $quotaDeptIds;
        }

        $hasOwnedQuota = $quotas->contains(function (Quota $quota) use ($user) {
            $dept = $quota->relationLoaded('departament')
                ? $quota->departament
                : Departament::find($quota->departament_id);

            return $dept
                && (int) $dept->user_id === (int) $user->id
                && $quota->peoples_x_departments_id === null;
        });

        if (! $hasOwnedQuota) {
            return $quotaDeptIds;
        }

        $ownedIds = Departament::where('user_id', $user->id)
            ->where(function ($q) {
                $q->where('tenant_pays_quota', false)
                    ->orWhereNull('tenant_pays_quota');
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $merged = array_values(array_unique(array_merge($quotaDeptIds, $ownedIds)));
        sort($merged);

        return $merged;
    }

    /**
     * Máximo de crédito consumible sobre un set de cuotas: por cada
     * periodo seleccionado, min(saldo total elegible entre los departamentos
     * del usuario en ese periodo, suma de todas las cuotas del set en ese
     * periodo). Así, el saldo de una unidad del propietario puede cubrir las
     * cuotas de otras unidades suyas en el mismo periodo.
     */
    public function maxApplicableForQuotas(Collection $quotas, ?User $user = null): float
    {
        $periodTotals = $this->quotaAmountsByPeriod($quotas);
        if ($periodTotals === []) {
            return 0.0;
        }

        $creditDeptIds = $this->creditDeptIdsForQuotas($quotas, $user);
        if ($creditDeptIds === []) {
            return 0.0;
        }

        $total = 0.0;
        foreach ($periodTotals as $periodKey => $periodQuotaAmount) {
            [$month, $year] = array_map('intval', explode('|', $periodKey));
            $periodCredit = (float) $this->getBalanceForDepartments(
                $creditDeptIds,
                $month,
                $year
            )['total'];

            $total += min($periodQuotaAmount, $periodCredit);
        }

        return round($total, 2);
    }

    /**
     * Suma de montos de cuotas por "mes|año" (solo cuotas mensuales),
     * ordenadas cronológicamente.
     */
    private function quotaAmountsByPeriod(Collection $quotas): array
    {
        $periods = [];
        foreach ($quotas as $quota) {
            if (! $quota->isMonthly()) {
                continue;
            }
            $month = (int) $quota->month;
            $year = $quota->resolvedYear();
            $key = $year * 100 + $month;
            if (! isset($periods[$key])) {
                $periods[$key] = [
                    'month' => $month,
                    'year' => $year,
                    'amount' => 0.0,
                ];
            }
            $periods[$key]['amount'] = round($periods[$key]['amount'] + (float) $quota->amount, 2);
        }

        ksort($periods);

        $amounts = [];
        foreach ($periods as $row) {
            $amounts[$row['month'].'|'.$row['year']] = $row['amount'];
        }

        return $amounts;
    }

    /**
     * Consume el saldo a favor de un pago consolidado multi-mes / multi-unidad:
     * recorre cada periodo del set, tomando los saldos elegibles de ese periodo
     * entre las unidades del usuario (priorizando las unidades presentes en el
     * periodo) con tope igual a la suma total de las cuotas del periodo, hasta
     * agotar $creditToApply.
     */
    public function applyCreditToConsolidated(Collection $quotas, float $creditToApply, Pay $pay): float
    {
        if ($creditToApply <= 0 || $quotas->isEmpty()) {
            return 0.0;
        }

        if ($this->wasAppliedToPay($pay)) {
            return round((float) CreditTransaction::query()
                ->where('pay_id', $pay->id)
                ->where('type', CreditTransaction::TYPE_APPLIED)
                ->sum('amount'), 2);
        }

        $periodTotals = $this->quotaAmountsByPeriod($quotas);
        if ($periodTotals === []) {
            // Sin periodo determinable no se consume crédito: un crédito
            // fijado a un mes nunca se aplica a una cuota de otro mes.
            return 0.0;
        }

        $user = $pay->user_id ? User::find($pay->user_id) : null;
        $creditDeptIds = $this->creditDeptIdsForQuotas($quotas, $user);
        if ($creditDeptIds === []) {
            return 0.0;
        }

        $totalApplied = 0.0;
        $remaining = round($creditToApply, 2);

        foreach ($periodTotals as $periodKey => $periodQuotaAmount) {
            if ($remaining <= 0) {
                break;
            }

            [$month, $year] = array_map('intval', explode('|', $periodKey));

            $periodDeptIds = $quotas
                ->filter(fn (Quota $q) => $q->isMonthly() && (int) $q->month === $month && $q->resolvedYear() === $year)
                ->pluck('departament_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->all();

            $periodQuotaRemaining = (float) $periodQuotaAmount;
            $eligible = $this->eligibleBalancesFor($creditDeptIds, $month, $year)
                ->sortBy(fn (CreditBalance $b) => [
                    in_array((int) $b->departament_id, $periodDeptIds, true) ? 0 : 1,
                    (int) $b->id,
                ]);

            foreach ($eligible as $creditBalance) {
                if ($remaining <= 0 || $periodQuotaRemaining <= 0) {
                    break;
                }

                $creditBalance = CreditBalance::whereKey($creditBalance->id)->lockForUpdate()->first();
                if (! $creditBalance || (float) $creditBalance->balance <= 0) {
                    continue;
                }

                $available = (float) $creditBalance->balance;
                $applied = round(min($remaining, $available, $periodQuotaRemaining), 2);

                if ($applied <= 0) {
                    continue;
                }

                $newBalance = round($available - $applied, 2);
                $creditBalance->update(['balance' => $newBalance]);

                CreditTransaction::create([
                    'departament_id' => (int) $creditBalance->departament_id,
                    'type' => CreditTransaction::TYPE_APPLIED,
                    'amount' => $applied,
                    'balance_after' => $newBalance,
                    'pay_id' => $pay->id,
                    'description' => 'Crédito consolidado aplicado en pago #'.$pay->pay_id,
                    'created_at' => now(),
                ]);

                $totalApplied = round($totalApplied + $applied, 2);
                $remaining = round($remaining - $applied, 2);
                $periodQuotaRemaining = round($periodQuotaRemaining - $applied, 2);
            }
        }

        return round($totalApplied, 2);
    }

    public function getHistory(Departament $dept): Collection
    {
        return CreditTransaction::where('departament_id', $dept->id)
            ->with(['pay', 'quota'])
            ->orderByDesc('created_at')
            ->get();
    }

    /**
     * Una fila por credit_balance (no se fusionan los meses): cada saldo
     * conserva su applicable_month/applicable_year originales para que el
     * listado admin muestre a qué mes aplica cada uno.
     */
    public function getAllWithBalance(?string $search = null): Collection
    {
        return CreditBalance::where('balance', '>', 0)
            ->with(['departament.owner', 'departament.availableOwner'])
            ->when($search, function ($query, $search) {
                $query->whereHas('departament', function ($q) use ($search) {
                    $q->where('number', 'like', "%{$search}%")
                        ->orWhereHas('owner', fn ($uq) => $uq->where('name', 'like', "%{$search}%"));
                });
            })
            ->orderByDesc('balance')
            ->get();
    }

    public function getAllTransactions(array $filters = []): LengthAwarePaginator
    {
        $query = CreditTransaction::with(['departament.owner', 'pay', 'quota'])
            ->orderByDesc('created_at');

        if (! empty($filters['departament_id'])) {
            $query->where('departament_id', $filters['departament_id']);
        }

        if (! empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        if (! empty($filters['date_from'])) {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }

        return $query->paginate($filters['per_page'] ?? 20);
    }

    private function eligibleBalancesFor(array $deptIds, int $month, int $year)
    {
        return CreditBalance::whereIn('departament_id', $deptIds)
            ->where('balance', '>', 0)
            ->where('applicable_month', $month)
            ->where(function ($q) use ($year) {
                $q->whereNull('applicable_year')
                    ->orWhere('applicable_year', $year);
            })
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }
}
