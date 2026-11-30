<?php

namespace App\Services;

use App\Models\MonthlyBills;
use App\Models\Multa;
use App\Models\Quota;
use App\Models\Rol;
use App\Models\Unit;
use App\Models\UnitCharge;
use App\Models\UnitTenant;
use App\Models\WaterReading;
use App\Notifications\RealtimeNotification;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MonthlyQuotaService
{
    public function generateForPeriod(int $month, int $year, ?MonthlyBills $budgetConfig = null): array
    {
        $budgetConfig ??= MonthlyBills::where('month', $month)
            ->where('year', $year)
            ->first();

        if (! $budgetConfig) {
            return ['generated' => 0, 'skipped' => 0];
        }

        $units = $this->getAllUnitsId();
        $units->load('peoples.user');

        $generated = 0;
        $skipped = 0;

        foreach ($units as $unit) {
            if ($this->makeQuotaOfMonth($unit, $month, $year, $budgetConfig)) {
                $generated++;
            } else {
                $skipped++;
            }
        }

        return ['generated' => $generated, 'skipped' => $skipped];
    }

    private function getAllUnitsId()
    {
        return Unit::select('id', 'number', 'participation_percentage', 'type')
            ->where(fn ($q) => $q->has('owner')->orWhereHas('peoples', fn ($q) => $q->where('type', Rol::INQUILINO)))
            ->get();
    }

    private function labelMonth($monthIndex)
    {
        $months = ['', 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

        return $months[$monthIndex];
    }

    private function makeQuotaOfMonth($unit, $month, $year, $budgetConfig): bool
    {
        if (! $this->checkIfNoPayQuota($unit->id, $month, $year)) {
            return false;
        }

        try {
            $activeTenantPivot = $this->findActiveTenantPivot($unit);
            $tenantPays = $unit->tenant_pays_quota ?? false;

            $maintenanceAmount = (intval($budgetConfig->total_maintenance_budget) * floatval($unit->participation_percentage)) / 100;

            $waterReading = WaterReading::where('unit_id', $unit->id)
                ->where('month', $month)
                ->where('year', $year)
                ->first();

            $waterAmount = 0;
            $waterReadingId = null;

            if ($waterReading) {
                $waterReadingId = $waterReading->id;
                $consumption = $waterReading->current_reading - $waterReading->previous_reading;
                $waterAmount = max(0, $consumption) * floatval($budgetConfig->water_price_per_m3);
            }

            $extraAmount = $this->getExtraAmountForUnit($unit->id, $month, $year);
            $totalAmount = $maintenanceAmount + $waterAmount + $extraAmount;

            $quota = Quota::create([
                'unit_id' => $unit->id,
                'unit_tenant_id' => ($tenantPays && $activeTenantPivot) ? $activeTenantPivot->id : null,
                'water_reading_id' => $waterReadingId,
                'maintenance_amount' => $maintenanceAmount,
                'water_amount' => $waterAmount,
                'extra_amount' => $extraAmount,
                'amount' => $totalAmount,
                'number' => 'A'.substr($unit->number, -3).'-'.$month.rand(1000, 9999),
                'month' => $month,
                'year' => $year,
                'due_date' => Carbon::create($year, $month, 1)->endOfMonth()->format('Y-m-d'),
                'type' => $unit->type == 1 ? 1 : 2,
                'description' => 'Cuota mensual: '.$this->labelMonth($month).' - '.$year,
                'status' => 1,
            ]);

            if ($quota && $extraAmount > 0) {
                $this->linkChargesToQuota($unit->id, $quota->id, $month, $year);
            }

            if ($quota) {
                // $this->sendNotifications($quota, $activeTenantPivot, $tenantPays);
            }

            return true;
        } catch (Exception $th) {
            Log::error("Error generando cuota para unidad {$unit->id}: ".$th->getMessage());

            return false;
        }
    }

    private function findActiveTenantPivot($unit): ?UnitTenant
    {
        return $unit->peoples
            ->where('type', Rol::INQUILINO)
            ->firstWhere(fn ($p) => $p->user && (int) $p->user->status !== 3 && ! $p->user->trashed());
    }

    public static function findActiveTenantPivotId(int $unitId): ?int
    {
        $pivot = UnitTenant::where('unit_id', $unitId)
            ->where('type', Rol::INQUILINO)
            ->whereHas('user', fn ($q) => $q->where('status', '!=', 3)->whereNull('deleted_at'))
            ->first();

        return $pivot?->id;
    }

    private function checkIfNoPayQuota($unitId, $month, $year)
    {
        return ! Quota::where('unit_id', $unitId)
            ->where('month', $month)
            ->whereYear('due_date', $year)
            ->exists();
    }

    private function sendNotifications($quota, $activeTenantPivot = null, bool $tenantPays = false)
    {
        $periodYear = (int) Carbon::parse($quota->due_date)->format('Y');
        $monthLabel = $this->labelMonth($quota->month);

        if ($activeTenantPivot && $tenantPays) {
            $this->notifyUser(
                $activeTenantPivot->user,
                "Cuota general mes: $monthLabel",
                "Hola, te hacemos llegar la cuota de mantenimiento por el mes: $monthLabel $periodYear. Por favor mantenerse al día",
                '/client/balance/list',
                ['quota_id' => $quota->id, 'color' => 'amber-8'],
            );

            $owner = $quota->unit->owner;
            if ($owner) {
                $this->notifyUser(
                    $owner,
                    'Cuota de tu unidad asignada a inquilino',
                    "Se generó la cuota de $monthLabel $periodYear para tu unidad {$quota->unit->number}. El inquilino {$activeTenantPivot->user->name} es responsable del pago.",
                    '/client/balance/list',
                    ['quota_id' => $quota->id, 'color' => 'amber-8', 'is_informative' => true],
                );
            }
        } else {
            $owner = $quota->unit->owner;
            if ($owner) {
                $this->notifyUser(
                    $owner,
                    "Cuota general mes: $monthLabel",
                    "Hola, te hacemos llegar la cuota de mantenimiento por el mes: $monthLabel $periodYear. Por favor mantenerse al día",
                    '/client/balance/list',
                    ['quota_id' => $quota->id, 'color' => 'amber-8'],
                );
            }
        }
    }

    private function notifyUser($user, $title, $message, $url, $meta): void
    {
        if (! $user) {
            return;
        }

        try {
            $user->notify(new RealtimeNotification(
                title: $title,
                message: $message,
                url: $url,
                meta: $meta,
            ));
        } catch (\Throwable $e) {
            Log::error('Error enviando notificacion de cuota: '.$e->getMessage());
        }
    }

    private function getExtraAmountForUnit(int $unitId, int $month, int $year): float
    {
        $chargesExtra = (float) UnitCharge::applicableForPeriod($month, $year)
            ->where('unit_id', $unitId)
            ->sum('monthly_amount');

        $multas = Multa::applicableForPeriod($month, $year)
            ->where('unit_id', $unitId)
            ->get();

        $multasExtra = (float) $multas->sum(fn ($m) => $m->monthly_amount);

        return round($chargesExtra + $multasExtra, 2);
    }

    private function linkChargesToQuota(int $unitId, int $quotaId, int $month, int $year): void
    {
        $charges = UnitCharge::applicableForPeriod($month, $year)
            ->where('unit_id', $unitId)
            ->get();

        foreach ($charges as $charge) {
            $monthIndex = ($year * 12 + $month) - ($charge->start_year * 12 + $charge->start_month) + 1;
            DB::table('charge_quota')->updateOrInsert(
                ['unit_charge_id' => $charge->id, 'quota_id' => $quotaId],
                ['installment_number' => $monthIndex]
            );
        }

        $multas = Multa::applicableForPeriod($month, $year)
            ->where('unit_id', $unitId)
            ->get();

        foreach ($multas as $multa) {
            $monthIndex = ($year * 12 + $month) - ($multa->start_year * 12 + $multa->start_month) + 1;
            DB::table('multa_quota')->updateOrInsert(
                ['multa_id' => $multa->id, 'quota_id' => $quotaId],
                ['installment_number' => $monthIndex]
            );
        }
    }
}
