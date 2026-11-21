<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Departament;
use App\Models\DepartmentCharge;
use App\Models\MonthlyBills;
use App\Models\Pay;
use App\Models\Quota;
use App\Models\Rol;
use App\Models\User;
use App\Services\MonthlyQuotaService;
use App\Services\QuotaPaymentEligibilityService;
use Carbon\Carbon;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class QuotaController extends Controller
{
    private function isPrivileged(?User $user): bool
    {
        return in_array($user?->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN], true);
    }

    /**
     * Un usuario ve las cuotas de las unidades que posee y las de las unidades
     * donde tiene el pivote como responsable del pago (peoples_x_departments_id).
     *
     * El tercer caso cubre los departamentos con tenant_pays_quota activo donde
     * el pivote de la cuota aun es NULL: al generarse la cuota antes de que el
     * propietario activara el flag, la columna nunca quedo seteada y el
     * inquilino veia la lista vacia. Aqui se resuelve por departamento, que es
     * la misma fuente de verdad que usa /api/user para el header.
     */
    private function scopeVisibleToUser(Builder $query, int $userId): Builder
    {
        return $query->visibleToUser($userId);
    }

    private function findQuotaForAuthUser(string $id, Request $request): Quota
    {
        $query = Quota::query();

        if (! $this->isPrivileged($request->user())) {
            $this->scopeVisibleToUser($query, (int) $request->user()->id);
        }

        return $query->findOrFail($id);
    }

    private function ensureAdmin(Request $request): ?JsonResponse
    {
        if (! in_array($request->user()->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN])) {
            return $this->returnFail(403, ['message' => 'No autorizado']);
        }

        return null;
    }

    /**
     * Lee el filtro departament_ids (acepta departament_ids[]=1 o departament_ids=1).
     */
    private function departamentIdsFrom(Request $request): array
    {
        $ids = $request->input('departament_ids', []);

        if (! is_array($ids)) {
            $ids = [$ids];
        }

        return array_values(array_filter(array_map('intval', $ids)));
    }

    /**
     * Lee el filtro quota_ids (acepta quota_ids[]=1&quota_ids[]=2 o quota_ids=1,2).
     */
    private function quotaIdsFrom(Request $request): array
    {
        $ids = $request->input('quota_ids', []);

        if (is_string($ids)) {
            $ids = explode(',', $ids);
        }

        if (! is_array($ids)) {
            $ids = [$ids];
        }

        return array_values(array_unique(array_filter(
            array_map('intval', $ids),
            fn (int $id) => $id > 0
        )));
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = Quota::baseAdminQuery();

        $departamentIds = $this->departamentIdsFrom($request);
        if ($departamentIds) {
            $query->whereIn('departament_id', $departamentIds);
        }

        if (! $this->isPrivileged($request->user())) {
            $this->scopeVisibleToUser($query, (int) $request->user()->id);
        }

        $groupedQuotas = Quota::groupConsolidatedByMonth($query->get());

        return $this->returnSuccess(200, $groupedQuotas);
    }

    public function adminMonthlySummary(Request $request)
    {
        if ($denied = $this->ensureAdmin($request)) {
            return $denied;
        }

        $departamentIds = $this->departamentIdsFrom($request);

        $query = Quota::baseAdminQuery();
        if ($departamentIds) {
            $query->whereIn('departament_id', $departamentIds);
        }
        $quotas = $query->get();

        $summaries = $quotas
            ->groupBy(function ($quota) {
                $year = $quota->due_date
                    ? Carbon::parse($quota->due_date)->year
                    : now()->year;

                return (int) $quota->month.'_'.$year;
            })
            ->map(function ($group) use ($departamentIds) {
                $first = $group->first();
                $month = (int) $first->month;
                $year = $first->due_date
                    ? (int) Carbon::parse($first->due_date)->year
                    : (int) now()->year;
                $aggregates = Quota::aggregateMonthlySummary($group);
                $pendingCount = Quota::countPendingQuotaPaymentsForMonth($month, $year, $departamentIds);

                return array_merge([
                    'month' => $month,
                    'year' => $year,
                    'month_label' => $first->month_label,
                    'due_date' => $first->due_date,
                    'pending_validation_count' => $pendingCount,
                    'has_pending_validation' => $pendingCount > 0,
                ], $aggregates);
            })
            ->values()
            ->sortByDesc(fn ($row) => $row['year'] * 100 + $row['month'])
            ->values();

        return $this->returnSuccess(200, $summaries);
    }

    public function adminGroupedByOwnerForMonth(Request $request, int $month)
    {
        if ($denied = $this->ensureAdmin($request)) {
            return $denied;
        }

        $year = (int) $request->query('year');
        if ($year < 2000) {
            return $this->returnFail(422, ['message' => 'El parámetro year es obligatorio.']);
        }

        $query = Quota::baseAdminQuery()
            ->forMonthYear($month, $year);

        $statusFilter = $request->query('status');
        if ($statusFilter !== null && $statusFilter !== '' && (int) $statusFilter !== 4) {
            $statusFilter = (int) $statusFilter;
            if ($statusFilter >= 0 && $statusFilter <= 3) {
                $query->where('status', $statusFilter);
            }
        }

        $ownerSearch = $request->query('owner_search');
        if ($ownerSearch) {
            $query->where(function ($q) use ($ownerSearch) {
                $q->whereHas('departament.owner', function ($q2) use ($ownerSearch) {
                    $q2->where('name', 'like', "%{$ownerSearch}%");
                })->orWhereHas('responsiblePivot.user', function ($q3) use ($ownerSearch) {
                    $q3->where('name', 'like', "%{$ownerSearch}%");
                });
            });
        }

        $deptSearch = $request->query('dept_search');
        if ($deptSearch) {
            $query->whereHas('departament', function ($q) use ($deptSearch) {
                $q->where('number', 'like', "%{$deptSearch}%");
            });
        }

        $quotas = $query->get();

        $grouped = Quota::groupConsolidatedByOwner($quotas);

        return $this->returnSuccess(200, $grouped);
    }

    public function getByMonth(Request $request, $month)
    {
        $quotas = Quota::with([
            'pays' => function ($query) {
                $query->where('status', '!=', 0)
                    ->orderByRaw('FIELD(pays.status, 1, 2, 6, 5, 4, 3)')
                    ->orderByDesc('pay_date');
            },
            'pays.payMethod',
            'departament.owner',
            'responsiblePivot.user',
            'waterReading',
            'departmentCharges.expense',
            'multas.rule',
        ])->orderBy('created_at', 'desc');

        if ($request->filled('departament_ids')) {
            $quotas->whereIn('departament_id', $request->departament_ids);
        } else {
            $userQuota = $request->owner ?? $request->user()->id;

            $this->scopeVisibleToUser($quotas, (int) $userQuota);
        }

        $quotas->where('month', $month);

        if ($request->filled('status')) {
            $quotas->where('status', (int) $request->status);
        }

        if ($request->filled('year')) {
            $quotas->whereYear('due_date', (int) $request->query('year'));
        }

        $quotaList = $quotas->get();

        $year = $request->filled('year')
            ? (int) $request->query('year')
            : ($quotaList->first()?->due_date
                ? Carbon::parse($quotaList->first()->due_date)->year
                : now()->year);

        $monthlyBill = MonthlyBills::query()
            ->where('month', $month)
            ->where('year', $year)
            ->latest('id')
            ->first();

        $expenses = $monthlyBill
            ? $monthlyBill->expenses()
                ->with(['provider:id,name', 'serviceCategory:id,name'])
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map(fn ($expense) => [
                    'id' => $expense->id,
                    'description' => $expense->description,
                    'amount' => (float) $expense->amount,
                    'invoice_number' => $expense->invoice_number,
                    'expense_type' => $expense->expense_type,
                    'provider' => $expense->provider?->name,
                    'service_category' => $expense->serviceCategory?->name,
                ])
            : collect();

        return response()->json([
            'code' => 200,
            'data' => $quotaList,
            'monthly_bill' => $monthlyBill
                ? [
                    'id' => $monthlyBill->id,
                    'month' => $monthlyBill->month,
                    'year' => $monthlyBill->year,
                    'water_price_per_m3' => (float) $monthlyBill->water_price_per_m3,
                    'total_water_bill_amount' => (float) $monthlyBill->total_water_bill_amount,
                    'total_water_consumption_m3' => (float) $monthlyBill->total_water_consumption_m3,
                    'common_water_consumption_m3' => (float) $monthlyBill->common_water_consumption_m3,
                    'monthly_budget' => (float) $monthlyBill->monthly_budget,
                    'total_maintenance_budget' => (float) $monthlyBill->total_maintenance_budget,
                ]
                : null,
            'expenses' => $expenses->values(),
            'total_expenses' => round((float) $expenses->sum('amount'), 2),
        ], 200);
    }

    /**
     * Detalle de un pago de cuotas para /client/pay/quotas/view/{id}.
     *
     * Un pago puede consolidar cuotas de varias unidades (propietario + inquilino
     * encargado, o varias unidades de una misma persona). Quien no pago el
     * consolidado completo solo ve las cuotas que le corresponden: las suyas o
     * las que le fueron asignadas via peoples_x_departments_id / tenant_pays_quota.
     *
     * El chequeo anterior intersectaba con apartaments(), que solo trae los
     * departamentos donde user_id = usuario, por lo que un inquilino encargado
     * recibia 403 incluso viendo el pago de su propia cuota.
     */
    public function getByPay($payId)
    {
        $pay = Pay::with(['quotas.departament.owner', 'quotas.waterReading', 'payMethod', 'user'])->find($payId);
        if (! $pay) {
            return $this->returnFail(404, 'Pago no encontrado');
        }

        $user = request()->user();

        if ($this->isPrivileged($user)) {
            return $this->returnSuccess(200, $pay);
        }

        $quotaIds = $pay->quotas->modelKeys();
        $visibleIds = Quota::visibleToUser((int) $user->id)
            ->whereIn('id', $quotaIds)
            ->pluck('id')
            ->all();

        if ($visibleIds === []) {
            return $this->returnFail(403, 'No autorizado');
        }

        // Quien registro el pago ya ve el consolidado completo. Los demas se
        // quedan solo con su cuota, conservando el orden original del pago.
        if ((int) $pay->user_id !== (int) $user->id) {
            $pay->setRelation('quotas', $pay->quotas
                ->filter(fn (Quota $quota) => in_array($quota->id, $visibleIds))
                ->values());

            // El frontend usa scoped_view para no mostrar el monto consolidado
            // del pago completo como si fuera el total del usuario.
            $pay->setAttribute('scoped_view', true);
        }

        return $this->returnSuccess(200, $pay);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        if ($denied = $this->ensureAdmin($request)) {
            return $denied;
        }

        $validator = Validator::make($request->all(), [
            'departament_id' => ['required', 'integer', 'exists:departaments,id'],
            'month' => ['required', 'integer', 'between:1,12'],
            'due_date' => ['required', 'date'],
            'maintenance_amount' => ['nullable', 'numeric', 'min:0'],
            'water_amount' => ['nullable', 'numeric', 'min:0'],
            'amount' => ['required', 'numeric', 'min:0'],
            'type' => ['nullable', 'integer', 'in:1,2'],
            'description' => ['nullable', 'string', 'max:500'],
            'status' => ['nullable', 'integer', 'in:0,1,2,3'],
        ]);

        if ($validator->fails()) {
            return $this->returnFail(422, $validator->errors()->first());
        }

        $quota = Quota::create([
            'departament_id' => $request->departament_id,
            'month' => $request->month,
            'due_date' => $request->due_date,
            'maintenance_amount' => $request->maintenance_amount ?? 0,
            'water_amount' => $request->water_amount ?? 0,
            'amount' => $request->amount,
            'type' => $request->type ?? 1,
            'description' => $request->description,
            'status' => $request->status ?? 1,
        ]);

        return $this->returnSuccess(200, $quota->load(['departament.owner']));
    }

    /**
     * Generate quotas for all departments for a given month/year.
     */
    public function generate(Request $request)
    {
        if ($denied = $this->ensureAdmin($request)) {
            return $denied;
        }

        $validator = Validator::make($request->all(), [
            'month' => ['required', 'integer', 'between:1,12'],
            'year' => ['required', 'integer', 'min:2000'],
            'maintenance_amount' => ['nullable', 'numeric', 'min:0'],
            'water_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        if ($validator->fails()) {
            return $this->returnFail(422, $validator->errors()->first());
        }

        $month = (int) $request->month;
        $year = (int) $request->year;

        $existingCount = Quota::where('month', $month)
            ->whereYear('due_date', $year)
            ->count();

        if ($existingCount > 0) {
            return $this->returnFail(409, "Ya existen {$existingCount} cuotas generadas para {$month}/{$year}. Elimínalas primero si deseas regenerarlas.");
        }

        $departaments = Departament::with('owner')->get();
        if ($departaments->isEmpty()) {
            return $this->returnFail(400, 'No hay departamentos registrados');
        }

        $created = 0;
        $dueDate = Carbon::create($year, $month, 10)->format('Y-m-d');

        foreach ($departaments as $departament) {
            $participation = (float) ($departament->participation_percentage ?? 100);
            $maintenanceAmount = $request->maintenance_amount
                ? round(($request->maintenance_amount * $participation) / 100, 2)
                : 0;
            $waterAmount = $request->water_amount ?? 0;
            $totalAmount = $maintenanceAmount + $waterAmount;

            if ($totalAmount <= 0) {
                continue;
            }

            $tenantPivotId = MonthlyQuotaService::findActiveTenantPivotId($departament->id);
            $tenantPays = $departament->tenant_pays_quota ?? false;

            Quota::create([
                'departament_id' => $departament->id,
                'peoples_x_departments_id' => ($tenantPays && $tenantPivotId) ? $tenantPivotId : null,
                'month' => $month,
                'due_date' => $dueDate,
                'maintenance_amount' => $maintenanceAmount,
                'water_amount' => $waterAmount,
                'amount' => $totalAmount,
                'type' => 1,
                'status' => 1,
            ]);

            $created++;
        }

        return $this->returnSuccess(200, [
            'created' => $created,
            'month' => $month,
            'year' => $year,
            'message' => "{$created} cuotas generadas para {$month}/{$year}",
        ]);
    }

    /**
     * Creación manual masiva de cuotas para las unidades de un usuario.
     *
     * El admin selecciona usuario, mes y año (globales) y por cada departamento
     * ingresa monto total, monto de agua y opcionalmente gastos (DepartmentCharge).
     * Los departamentos que ya tengan cuota en ese periodo se omiten y se reportan.
     */
    public function storeBatch(Request $request): JsonResponse
    {
        if ($denied = $this->ensureAdmin($request)) {
            return $denied;
        }

        $validator = Validator::make($request->all(), [
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'month' => ['required', 'integer', 'between:1,12'],
            'year' => ['required', 'integer', 'min:2020'],
            'departments' => ['required', 'array', 'min:1'],
            'departments.*.departament_id' => ['required', 'integer', 'exists:departaments,id'],
            'departments.*.total_amount' => ['required', 'numeric', 'min:0'],
            'departments.*.water_amount' => ['nullable', 'numeric', 'min:0'],
            'departments.*.charges' => ['nullable', 'array'],
            'departments.*.charges.*.id' => ['nullable', 'integer', 'exists:department_charges,id'],
            'departments.*.charges.*.description' => ['required_without:departments.*.charges.*.id', 'string', 'max:500'],
            'departments.*.charges.*.total_amount' => ['required_without:departments.*.charges.*.id', 'numeric', 'min:0.01'],
            'departments.*.charges.*.installments' => ['required_without:departments.*.charges.*.id', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return $this->returnFail(422, $validator->errors()->first());
        }

        $month = (int) $request->month;
        $year = (int) $request->year;

        $created = 0;
        $skipped = [];

        try {
            DB::beginTransaction();

            foreach ($request->departments as $deptInput) {
                $departamentId = (int) $deptInput['departament_id'];
                if ($deptInput['total_amount'] > 0) {
                    $exists = Quota::where('departament_id', $departamentId)
                        ->where('month', $month)
                        ->where('year', $year)
                        ->exists();

                    if ($exists) {
                        $skipped[] = [
                            'departament_id' => $departamentId,
                            'number' => Departament::where('id', $departamentId)->value('number'),
                            'reason' => 'Ya existe una cuota para este periodo',
                        ];

                        continue;
                    }

                    $departament = Departament::findOrFail($departamentId);

                    $chargesToLink = [];
                    foreach ($deptInput['charges'] ?? [] as $chargeInput) {
                        if (! empty($chargeInput['id'])) {
                            $existingCharge = DepartmentCharge::find($chargeInput['id']);
                            if ($existingCharge && $existingCharge->departament_id == $departamentId) {
                                $chargesToLink[] = $existingCharge;
                            }

                            continue;
                        }

                        $monthlyAmount = round($chargeInput['total_amount'] / $chargeInput['installments'], 2);

                        $charge = DepartmentCharge::create([
                            'departament_id' => $departamentId,
                            'description' => $chargeInput['description'],
                            'total_amount' => $chargeInput['total_amount'],
                            'monthly_amount' => $monthlyAmount,
                            'installments' => $chargeInput['installments'],
                            'paid_installments' => 0,
                            'status' => 1,
                            'start_month' => $month,
                            'start_year' => $year,
                        ]);

                        $chargesToLink[] = $charge;
                    }

                    $extraAmount = round(collect($chargesToLink)->sum('monthly_amount'), 2);

                    $waterAmount = round((float) ($deptInput['water_amount'] ?? 0), 2);
                    $totalAmount = round((float) $deptInput['total_amount'], 2);
                    $maintenanceAmount = round($totalAmount - $waterAmount, 2);
                    $amount = round($totalAmount + $extraAmount, 2);

                    $tenantPivotId = MonthlyQuotaService::findActiveTenantPivotId($departamentId);
                    $tenantPays = $departament->tenant_pays_quota ?? false;

                    $months = ['', 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

                    $quota = Quota::create([
                        'departament_id' => $departamentId,
                        'peoples_x_departments_id' => ($tenantPays && $tenantPivotId) ? $tenantPivotId : null,
                        'month' => $month,
                        'year' => $year,
                        'due_date' => Carbon::create($year, $month, 1)->endOfMonth()->format('Y-m-d'),
                        'maintenance_amount' => $maintenanceAmount,
                        'water_amount' => $waterAmount,
                        'extra_amount' => $extraAmount,
                        'amount' => $amount,
                        'number' => 'A'.substr($departament->number, -3).'-'.$month.rand(1000, 9999),
                        'type' => $departament->type == 1 ? 1 : 2,
                        'description' => 'Cuota manual: '.$months[$month].' - '.$year,
                        'status' => 1,
                    ]);

                    // Vincular los charges a la cuota recien creada
                    foreach ($chargesToLink as $charge) {
                        $monthIndex = ($year * 12 + $month) - ($charge->start_year * 12 + $charge->start_month) + 1;
                        if ($monthIndex < 1) {
                            continue;
                        }
                        DB::table('charge_quota')->updateOrInsert(
                            ['department_charge_id' => $charge->id, 'quota_id' => $quota->id],
                            ['installment_number' => $monthIndex]
                        );
                    }

                    $created++;
                }
            }

            DB::commit();
        } catch (Exception $e) {
            DB::rollBack();

            return $this->returnFail(500, 'Error creando cuotas: '.$e->getMessage());
        }

        return $this->returnSuccess(200, [
            'created' => $created,
            'skipped' => $skipped,
            'month' => $month,
            'year' => $year,
            'message' => "{$created} cuotas creadas, ".count($skipped).' omitidas',
        ]);
    }

    private function formatUnitQuota(Quota $item, int $currentQuotaId): array
    {
        return [
            'id' => $item->id,
            'departament_id' => $item->departament_id,
            'number' => $item->departament?->number,
            'type' => $item->departament?->type,
            'type_short' => match ((int) ($item->departament?->type)) {
                1 => 'DPT',
                2 => 'EST',
                3 => 'DPO',
                4 => 'LAV',
                default => 'UNI',
            },
            'type_label' => $item->departament?->type_label,
            'maintenance_amount' => (float) $item->maintenance_amount,
            'water_amount' => (float) $item->water_amount,
            'extra_amount' => (float) $item->extra_amount,
            'amount' => (float) $item->amount,
            'status' => $item->status,
            'status_label' => $item->status_label,
            'status_color' => $item->status_color,
            'participation_percentage' => $item->departament?->participation_percentage,
            'has_water_reading' => (bool) $item->water_reading_id,
            'water_reading_id' => $item->water_reading_id,
            'waterReading' => $item->waterReading,
            'multas' => $item->multas
                ->map(fn ($multa) => [
                    'id' => $multa->id,
                    'description' => $multa->description,
                    'rule' => $multa->rule ? [
                        'id' => $multa->rule->id,
                        'code' => $multa->rule->code,
                        'title' => $multa->rule->title,
                    ] : null,
                    'amount' => (float) $multa->amount,
                    'monthly_amount' => (float) $multa->monthly_amount,
                    'installments' => (int) $multa->installments,
                    'paid_installments' => (int) $multa->paid_installments,
                    'status' => (int) $multa->status,
                    'installment_number' => (int) ($multa->pivot?->installment_number ?? 0),
                ])
                ->values(),
            'is_current' => (int) $item->id === $currentQuotaId,
        ];
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, string $id)
    {
        // findQuotaForAuthUser ya cubre a los propietarios, al responsable del
        // pago (peoples_x_departments_id) y al inquilino responsable del departamento.
        // El chequeo anterior basado en $user->units() solo cubria unidades
        // propias, por lo que un inquilino responsable recibia 403.
        $quota = $this->findQuotaForAuthUser($id, $request);

        $quota->load([
            'departament.owner',
            'pays' => function ($query) {
                $query->where('status', '!=', 0)
                    ->orderByRaw('FIELD(pays.status, 1, 2, 6, 5, 4, 3)')
                    ->orderByDesc('pay_date');
            },
            'pays.payMethod',
            'responsiblePivot.user',
            'waterReading',
            'departmentCharges.expense',
            'multas.rule',
        ]);

        $month = $quota->month;
        $year = $quota->year ?? ($quota->due_date ? Carbon::parse($quota->due_date)->year : now()->year);

        $monthlyBill = MonthlyBills::query()
            ->where('month', $month)
            ->where('year', $year)
            ->latest('id')
            ->first();

        $data = $quota->toArray();
        $data['maintenance_participation_percentage'] = $quota->departament?->participation_percentage;
        $data['maintenance_budget_total'] = $monthlyBill?->total_maintenance_budget;

        $selectedQuotaIds = $this->quotaIdsFrom($request);

        $responsibleUnits = collect();
        $unitQuotas = collect();

        if ($selectedQuotaIds !== []) {
            // La cuota del segmento {id} es la referencia de la vista; si el
            // cliente no la incluyó en quota_ids, se agrega para que el total
            // seleccionado siempre la contenga.
            if (! in_array((int) $quota->id, $selectedQuotaIds, true)) {
                $selectedQuotaIds[] = (int) $quota->id;
            }

            $selectedQuery = Quota::query()
                ->with([
                    'departament:id,number,type,area,participation_percentage,tenant_pays_quota',
                    'waterReading:id,departament_id,month,year,previous_reading,current_reading,m3_price',
                    'multas.rule',
                ])
                ->whereIn('id', $selectedQuotaIds)
                ->orderBy('type')
                ->orderBy('number');

            if (! $this->isPrivileged($request->user())) {
                $this->scopeVisibleToUser($selectedQuery, (int) $request->user()->id);
            }

            $selectedQuotas = $selectedQuery->get();

            if ($selectedQuotas->count() !== count($selectedQuotaIds)) {
                return $this->returnFail(404, 'Cuota no encontrada');
            }

            $primaryYear = $quota->resolvedYear();
            $hasDifferentPeriod = $selectedQuotas->contains(
                fn (Quota $item) => (int) $item->month !== (int) $quota->month
                    || $item->resolvedYear() !== $primaryYear
            );

            if ($hasDifferentPeriod) {
                return $this->returnFail(422, 'Todas las cuotas seleccionadas deben pertenecer al mismo periodo.');
            }

            $responsibleUnits = $selectedQuotas
                ->map(fn (Quota $item) => $item->departament)
                ->filter()
                ->unique('id')
                ->sortBy([
                    ['type', 'asc'],
                    ['number', 'asc'],
                ])
                ->values();

            $unitQuotas = $selectedQuotas
                ->map(fn (Quota $item) => $this->formatUnitQuota($item, (int) $quota->id))
                ->values();
        } else {
            $tenantPays = (bool) ($quota->departament?->tenant_pays_quota);
            $responsibleUserId = ($tenantPays && $quota->responsiblePivot?->user_id)
                ? $quota->responsiblePivot->user_id
                : $quota->departament?->user_id;

            if ($responsibleUserId) {
                $responsibleUnits = Departament::query()
                    ->where('user_id', $responsibleUserId)
                    ->orderBy('type')
                    ->orderBy('number')
                    ->get(['id', 'number', 'type', 'area', 'participation_percentage']);
            }

            if ($responsibleUnits->isNotEmpty()) {
                $unitQuotas = Quota::query()
                    ->with([
                        'departament:id,number,type,participation_percentage,tenant_pays_quota',
                        'waterReading:id,departament_id,month,year,previous_reading,current_reading,m3_price',
                        'multas.rule',
                    ])
                    ->whereIn('departament_id', $responsibleUnits->pluck('id'))
                    ->where('month', $month)
                    ->where(function ($q) use ($year) {
                        $q->where('year', $year)
                            ->orWhereNull('year');
                    })
                    ->orderBy('type')
                    ->orderBy('number')
                    ->get()
                    ->map(fn (Quota $item) => $this->formatUnitQuota($item, (int) $quota->id))
                    ->values();
            }
        }

        $data['responsible_units'] = $responsibleUnits;
        $data['predio'] = $responsibleUnits->pluck('number')->filter()->values();
        $data['unit_quotas'] = $unitQuotas->values();
        $data['unit_quotas_total'] = round((float) $unitQuotas->sum('amount'), 2);

        $data['owner_profile'] = [
            'name' => $quota->departament?->owner?->name,
            'document' => $quota->departament?->owner?->dni,
            'email' => $quota->departament?->owner?->email,
            'type_label' => $quota->departament?->type_label,
        ];

        $expenses = $monthlyBill
            ? $monthlyBill->expenses()
                ->with(['provider:id,name', 'serviceCategory:id,name'])
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map(fn ($expense) => [
                    'id' => $expense->id,
                    'description' => $expense->description,
                    'amount' => (float) $expense->amount,
                    'invoice_number' => $expense->invoice_number,
                    'expense_type' => $expense->expense_type,
                    'provider' => $expense->provider?->name,
                    'service_category' => $expense->serviceCategory?->name,
                ])
            : collect();

        $waterReading = $quota->waterReading;
        $waterConsumption = 0;
        $waterPricePerM3 = 0.0;
        if ($waterReading) {
            $waterConsumption = max(
                0,
                (float) $waterReading->current_reading - (float) $waterReading->previous_reading
            );
            $waterPricePerM3 = (float) ($waterReading->m3_price ?: $monthlyBill?->water_price_per_m3 ?: 0);
        } elseif ($monthlyBill) {
            $waterPricePerM3 = (float) $monthlyBill->water_price_per_m3;
        }

        $collectionRate = ($monthlyBill && $monthlyBill->total_maintenance_budget > 0)
            ? round(($monthlyBill->monthly_budget / $monthlyBill->total_maintenance_budget) * 100, 4)
            : 0;

        $data['monthly_bill'] = $monthlyBill
            ? [
                'id' => $monthlyBill->id,
                'month' => $monthlyBill->month,
                'year' => $monthlyBill->year,
                'water_price_per_m3' => (float) $monthlyBill->water_price_per_m3,
                'total_water_bill_amount' => (float) $monthlyBill->total_water_bill_amount,
                'total_water_consumption_m3' => (float) $monthlyBill->total_water_consumption_m3,
                'common_water_consumption_m3' => (float) $monthlyBill->common_water_consumption_m3,
                'common_water_cost' => round(
                    (float) $monthlyBill->common_water_consumption_m3 * (float) $monthlyBill->water_price_per_m3,
                    2
                ),
                'monthly_budget' => (float) $monthlyBill->monthly_budget,
                'total_maintenance_budget' => (float) $monthlyBill->total_maintenance_budget,
            ]
            : null;

        $data['expenses'] = $expenses->values();
        $data['total_expenses'] = round((float) $expenses->sum('amount'), 2);

        $dueDateFormatted = null;
        if ($quota->due_date) {
            $dueDateFormatted = Carbon::parse($quota->due_date)->format('d/m/Y');
        }

        $data['receipt'] = [
            'due_date' => $dueDateFormatted,
            'collection_rate' => $collectionRate,
            'water_consumption' => round($waterConsumption, 3),
            'water_price_per_m3' => round($waterPricePerM3, 4),
        ];

        // Consolidated quotas from the same payment
        $consolidatedQuotas = collect([]);
        $pay = null;
        if ($quota->status == 3 && $quota->pays->isNotEmpty()) {
            $pay = $quota->pays->firstWhere('status', 2)
                ?? $quota->pays->firstWhere('status', 1)
                ?? $quota->pays->first();
            $quotaIds = $pay->consolidatedQuotaIds();
            $otherIds = array_filter($quotaIds, fn ($id) => (int) $id !== (int) $quota->id);

            // Si la vista pidió un conjunto explícito, no mostrar cuotas del
            // pago consolidado que queden fuera de esa selección.
            if ($selectedQuotaIds !== []) {
                $otherIds = array_values(array_intersect($otherIds, $selectedQuotaIds));
            }

            if ($otherIds) {
                $consolidatedQuotas = Quota::query()
                    ->with([
                        'departament:id,number,type,participation_percentage',
                        'waterReading:id,departament_id,month,year,previous_reading,current_reading,m3_price',
                    ])
                    ->whereIn('id', $otherIds)
                    ->get();
            }
        }

        $data['consolidated_quotas'] = $consolidatedQuotas;
        $data['pay'] = $pay
            ? $pay->load('payMethod')
            : null;

        return $this->returnSuccess(200, $data);
    }

    /**
     * GET /api/quotas/payment-eligibility/{id?}
     *
     * Le dice al formulario de pago (payForm.vue) si el usuario puede pagar las
     * cuotas indicadas, y si no, que cuota bloqueante debe saldar primero.
     *
     * Acepta una cuota simple via el segmento {id} o un pago consolidado via
     * ?quota_ids[]=. La regla de orden de meses vive en el service, que es la
     * misma que usa PayController::storePay, de modo que lo que ve el frontend
     * coincide con lo que decide el backend al registrar el pago.
     */
    public function paymentEligibility(Request $request, ?string $id = null): JsonResponse
    {
        $quotaIds = array_filter(array_map('intval', (array) $request->input('quota_ids', [])));

        if ($quotaIds === [] && $id !== null) {
            $quotaIds = [(int) $id];
        }

        if ($this->isPrivileged($request->user())) {
            // Misma exencion que storePay: el administrador registra pagos de
            // escritorio para saldar morosidad, el orden de meses no aplica.
            return $this->returnSuccess(200, [
                'payable' => true,
                'reason' => null,
                'blocked_by' => null,
                'message' => null,
            ]);
        }

        $result = (new QuotaPaymentEligibilityService)
            ->checkPaymentReadiness((int) $request->user()->id, $quotaIds);

        return $this->returnSuccess(200, $result);
    }

    /**
     * GET /api/quotas/by-owner/{owner}
     *
     * Cuotas mensuales pendientes de un usuario (propietario o responsable),
     * agrupadas por mes. Existe para registerPay.vue: el administrador elige
     * un usuario y ve todas sus deudas de varios meses en un solo listado para
     * seleccionarlas y registrar un unico pago consolidado.
     *
     * La visibilidad se resuelve con el mismo scope que usa getByMonth para el
     * parametro owner (visibleToUser), de modo que un inquilino responsable
     * aparezca igual en ambos endpoints.
     */
    public function getPendingByOwner(Request $request, $owner): JsonResponse
    {
        if ($denied = $this->ensureAdmin($request)) {
            return $denied;
        }

        $status = (int) $request->query('status', 1);

        $query = Quota::baseAdminQuery()
            ->monthly()
            ->where('status', $status);

        $this->scopeVisibleToUser($query, (int) $owner);

        return $this->returnSuccess(200, Quota::groupConsolidatedByMonth($query->get()));
    }

    public function clientWaterDetail(Request $request, string $id)
    {
        $quota = $this->findQuotaForAuthUser($id, $request)
            ->load([
                'waterReading:id,departament_id,month,year,previous_reading,current_reading,m3_price,photo,created_at',
                'departament:id,number,participation_percentage,user_id',
            ]);

        if (! $quota->waterReading) {
            return $this->returnFail(404, 'La cuota no tiene medición de agua asociada');
        }

        $consumptionM3 = max(
            0,
            (float) $quota->waterReading->current_reading - (float) $quota->waterReading->previous_reading
        );

        return $this->returnSuccess(200, [
            'quota_id' => $quota->id,
            'water_reading_id' => $quota->water_reading_id,
            'month' => $quota->waterReading->month,
            'year' => $quota->waterReading->year,
            'departament' => $quota->departament,
            'previous_reading' => $quota->waterReading->previous_reading,
            'current_reading' => $quota->waterReading->current_reading,
            'water_consumption_m3' => round($consumptionM3, 2),
            'water_price_per_m3' => $quota->waterReading->m3_price,
            'water_amount' => $quota->water_amount,
            'photo' => $quota->waterReading->photo,
            'created_at' => $quota->waterReading->created_at,
        ]);
    }

    public function clientMaintenanceDetail(Request $request, string $id)
    {
        $quota = $this->findQuotaForAuthUser($id, $request)
            ->load([
                'departament:id,number,participation_percentage,user_id',
                'waterReading:id,month,year',
            ]);

        $month = $quota->waterReading?->month ?? $quota->month;
        $year = $quota->waterReading?->year;

        if (! $year && $quota->due_date) {
            $year = Carbon::parse($quota->due_date)->year;
        }

        $monthlyBill = null;
        if ($month && $year) {
            $monthlyBill = MonthlyBills::query()
                ->select('id', 'month', 'year', 'total_maintenance_budget')
                ->where('month', $month)
                ->where('year', $year)
                ->latest('id')
                ->first();
        }

        return $this->returnSuccess(200, [
            'quota_id' => $quota->id,
            'monthly_bill_id' => $monthlyBill?->id,
            'month' => $month,
            'year' => $year,
            'departament' => $quota->departament,
            'maintenance_amount' => $quota->maintenance_amount,
            'maintenance_participation_percentage' => $quota->departament?->participation_percentage,
            'maintenance_budget_total' => $monthlyBill?->total_maintenance_budget,
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Quota $quota)
    {
        if ($denied = $this->ensureAdmin($request)) {
            return $denied;
        }

        $validator = Validator::make($request->all(), [
            'departament_id' => ['nullable', 'integer', 'exists:departaments,id'],
            'month' => ['nullable', 'integer', 'between:1,12'],
            'due_date' => ['nullable', 'date'],
            'maintenance_amount' => ['nullable', 'numeric', 'min:0'],
            'water_amount' => ['nullable', 'numeric', 'min:0'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'type' => ['nullable', 'integer', 'in:1,2'],
            'description' => ['nullable', 'string', 'max:500'],
            'status' => ['nullable', 'integer', 'in:0,1,2,3'],
        ]);

        if ($validator->fails()) {
            return $this->returnFail(422, $validator->errors()->first());
        }

        $data = $request->only([
            'departament_id', 'month', 'due_date',
            'maintenance_amount', 'water_amount', 'amount',
            'type', 'description', 'status',
        ]);
        $data = array_filter($data, fn ($v) => $v !== null && $v !== '');

        $quota->update($data);

        return $this->returnSuccess(200, $quota->fresh()->load(['departament.owner']));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Quota $quota)
    {
        $user = request()->user();
        if (! in_array($user->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN])) {
            return $this->returnFail(403, 'No autorizado');
        }

        try {
            $quota->delete();

            return $this->returnSuccess(200, 'Cuota eliminada correctamente');
        } catch (Exception $e) {
            return $this->returnFail(500, 'Error al eliminar la cuota');
        }
    }
}
