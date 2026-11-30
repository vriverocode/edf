<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UnitCharge;
use App\Models\Expense;
use App\Models\Quota;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class UnitChargeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = UnitCharge::with(['unit', 'expense'])
            ->orderBy('created_at', 'desc');

        if ($request->filled('unit_id')) {
            $query->where('unit_id', $request->unit_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->whereHas('unit', fn ($q) => $q->where('number', 'like', "%{$search}%"))
                ->orWhere('description', 'like', "%{$search}%");
        }

        $perPage = $request->filled('per_page') ? intval($request->per_page) : 12;
        $paginator = $query->paginate($perPage);

        return $this->returnSuccess(200, [
            'pagination' => $paginator,
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $charge = UnitCharge::with(['unit', 'expense', 'quotas'])->find($id);

        if (! $charge) {
            return $this->returnFail(404, 'Cargo no encontrado');
        }

        return $this->returnSuccess(200, $charge);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'unit_id' => 'required|exists:units,id',
            'expense_id' => 'nullable|exists:expenses,id',
            'description' => 'required|string|max:500',
            'total_amount' => 'required|numeric|min:0.01',
            'installments' => 'required|integer|min:1',
            'start_month' => 'required|integer|between:1,12',
            'start_year' => 'required|integer|min:2020',
        ]);

        if ($validator->fails()) {
            return $this->returnFail(422, $validator->errors()->first());
        }

        $monthlyAmount = round($request->total_amount / $request->installments, 2);

        $charge = UnitCharge::create([
            'unit_id' => $request->unit_id,
            'expense_id' => $request->expense_id,
            'description' => $request->description,
            'total_amount' => $request->total_amount,
            'monthly_amount' => $monthlyAmount,
            'installments' => $request->installments,
            'paid_installments' => 0,
            'status' => 1,
            'start_month' => $request->start_month,
            'start_year' => $request->start_year,
        ]);

        $this->updateExistingQuotas($charge);

        return $this->returnSuccess(200, $charge->load('unit'));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $charge = UnitCharge::find($id);

        if (! $charge) {
            return $this->returnFail(404, 'Cargo no encontrado');
        }

        $validator = Validator::make($request->all(), [
            'unit_id' => 'required|exists:units,id',
            'expense_id' => 'nullable|exists:expenses,id',
            'description' => 'required|string|max:500',
            'total_amount' => 'required|numeric|min:0.01',
            'installments' => 'required|integer|min:1',
            'start_month' => 'required|integer|between:1,12',
            'start_year' => 'required|integer|min:2020',
        ]);

        if ($validator->fails()) {
            return $this->returnFail(422, $validator->errors()->first());
        }

        $monthlyAmount = round($request->total_amount / $request->installments, 2);

        $charge->update([
            'unit_id' => $request->unit_id,
            'expense_id' => $request->expense_id,
            'description' => $request->description,
            'total_amount' => $request->total_amount,
            'monthly_amount' => $monthlyAmount,
            'installments' => $request->installments,
            'start_month' => $request->start_month,
            'start_year' => $request->start_year,
        ]);

        $this->updateExistingQuotas($charge);

        return $this->returnSuccess(200, $charge->fresh()->load('unit'));
    }

    public function destroy(int $id): JsonResponse
    {
        $charge = UnitCharge::find($id);

        if (! $charge) {
            return $this->returnFail(404, 'Cargo no encontrado');
        }

        $this->removeExtrasFromQuotas($charge);
        $charge->delete();

        return $this->returnSuccess(200, ['message' => 'Cargo eliminado correctamente']);
    }

    public function history(int $id): JsonResponse
    {
        $charge = UnitCharge::with(['quotas' => function ($q) {
            $q->with('pays')->orderBy('month')->orderBy('year');
        }])->find($id);

        if (! $charge) {
            return $this->returnFail(404, 'Cargo no encontrado');
        }

        $history = $charge->quotas->map(function ($quota) {
            $pay = $quota->pays->firstWhere('status', 2)
                ?? $quota->pays->where('status', '!=', 0)->first();

            return [
                'quota_id' => $quota->id,
                'month' => $quota->month,
                'year' => $quota->year,
                'amount' => $quota->extra_amount,
                'status' => $quota->status_label,
                'paid' => (int) $quota->status === 3,
                'pay_date' => $pay?->pay_date,
            ];
        });

        return $this->returnSuccess(200, [
            'charge' => $charge,
            'history' => $history,
        ]);
    }

    public function availableExpenses(): JsonResponse
    {
        $expenses = Expense::where('status', 3)
            ->whereNull('unit_charges.expense_id')
            ->where('is_template', false)
            ->leftJoin('unit_charges', 'expenses.id', '=', 'unit_charges.expense_id')
            ->select('expenses.*')
            ->whereNull('unit_charges.id')
            ->orderBy('expenses.created_at', 'desc')
            ->get();

        return $this->returnSuccess(200, $expenses);
    }

    private function updateExistingQuotas(UnitCharge $charge): void
    {
        $existingQuotas = DB::table('quotas')
            ->where('unit_id', $charge->unit_id)
            ->whereRaw('(year * 12 + month) >= ? * 12 + ?', [$charge->start_year, $charge->start_month])
            ->whereRaw('(year * 12 + month) < ? * 12 + ?', [
                $charge->start_year + (int) (($charge->start_month + $charge->installments - 1) / 12),
                (($charge->start_month + $charge->installments - 1) % 12) + 1,
            ])
            ->get();

        foreach ($existingQuotas as $quota) {
            $quotaModel = Quota::find($quota->id);
            $currentMonthIndex = ($quota->year * 12 + $quota->month) - ($charge->start_year * 12 + $charge->start_month) + 1;

            if ($currentMonthIndex >= 1 && $currentMonthIndex <= $charge->installments) {
                DB::table('charge_quota')->updateOrInsert(
                    ['unit_charge_id' => $charge->id, 'quota_id' => $quota->id],
                    ['installment_number' => $currentMonthIndex]
                );

                $totalExtraCharges = DB::table('charge_quota')
                    ->join('unit_charges', 'unit_charges.id', '=', 'charge_quota.unit_charge_id')
                    ->where('charge_quota.quota_id', $quota->id)
                    ->sum('unit_charges.monthly_amount');

                $multasLinked = DB::table('multa_quota')
                    ->join('multas', 'multas.id', '=', 'multa_quota.multa_id')
                    ->where('multa_quota.quota_id', $quota->id)
                    ->select('multas.amount', 'multas.installments')
                    ->get();
                $totalMultas = 0;
                foreach ($multasLinked as $m) {
                    $inst = max(1, (int) ($m->installments ?? 1));
                    $totalMultas += round(((float) $m->amount) / $inst, 2);
                }

                $totalExtra = round($totalExtraCharges + $totalMultas, 2);

                Quota::where('id', $quota->id)->update([
                    'extra_amount' => $totalExtra,
                    'amount' => round($quota->maintenance_amount + $quota->water_amount + $totalExtra, 2),
                ]);
            }
        }
    }

    private function removeExtrasFromQuotas(UnitCharge $charge): void
    {
        $linkedQuotas = DB::table('charge_quota')
            ->where('unit_charge_id', $charge->id)
            ->pluck('quota_id');

        DB::table('charge_quota')->where('unit_charge_id', $charge->id)->delete();

        foreach ($linkedQuotas as $quotaId) {
            $totalExtraCharges = DB::table('charge_quota')
                ->join('unit_charges', 'unit_charges.id', '=', 'charge_quota.unit_charge_id')
                ->where('charge_quota.quota_id', $quotaId)
                ->sum('unit_charges.monthly_amount');

            $multasLinked = DB::table('multa_quota')
                ->join('multas', 'multas.id', '=', 'multa_quota.multa_id')
                ->where('multa_quota.quota_id', $quotaId)
                ->select('multas.amount', 'multas.installments')
                ->get();
            $totalMultas = 0;
            foreach ($multasLinked as $m) {
                $inst = max(1, (int) ($m->installments ?? 1));
                $totalMultas += round(((float) $m->amount) / $inst, 2);
            }

            $totalExtra = round($totalExtraCharges + $totalMultas, 2);

            $quota = Quota::find($quotaId);
            if ($quota) {
                $quota->update([
                    'extra_amount' => $totalExtra,
                    'amount' => round($quota->maintenance_amount + $quota->water_amount + $totalExtra, 2),
                ]);
            }
        }
    }
}
