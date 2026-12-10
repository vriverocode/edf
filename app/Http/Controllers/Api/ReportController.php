<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exports\DelinquentsExport;
use App\Exports\EntriesOutsExport;
use App\Exports\MonthlyPaymentsExport;
use App\Exports\PaymentsExport;
use App\Exports\ReservationsReportExport;
use App\Exports\UserQuotasExport;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\CreditTransaction;
use App\Models\Departament;
use App\Models\Expense;
use App\Models\Pay;
use App\Models\Provider;
use App\Models\Quota;
use App\Models\Rol;
use App\Models\User;
use App\Models\Visit;
use App\Models\WaterReading;
use App\Notifications\RealtimeNotification;
use App\Services\CreditService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReportController extends Controller
{
    public function bookings(Request $request): JsonResponse
    {
        $filters = $this->getValidatedFilters($request);

        $perPage = (int) ($filters['per_page'] ?? 25);

        $query = Booking::with(['user.rol', 'departament', 'comunArea', 'pay'])
            ->filter($filters);

        if (! $filters['include_cancelled'] && (int) $filters['status'] === -1) {
            $query->where('status', '>', 0);
        }

        $bookings = $query->orderBy('date', 'desc')->paginate($perPage);

        return $this->returnSuccess(200, $bookings);
    }

    public function downloadBookingsExcel(Request $request): BinaryFileResponse
    {
        $filters = $this->getValidatedFilters($request);

        $filename = 'reporte-reservas-'.now()->format('Y-m-d-His').'.xlsx';

        return Excel::download(new ReservationsReportExport($filters), $filename);
    }

    public function bookingsMetrics(Request $request): JsonResponse
    {
        $dateFrom = $request->query('date_from');
        $dateTo = $request->query('date_to');

        $base = Booking::query();
        if ($dateFrom) {
            $base->whereDate('date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $base->whereDate('date', '<=', $dateTo);
        }

        $total = (clone $base)->count();
        $canceladas = (clone $base)->where('status', 0)->count();
        $pendientesPago = (clone $base)->where('status', 1)->count();
        $pendientesAprob = (clone $base)->where('status', 2)->count();
        $exitosas = (clone $base)->where('status', 3)->count();
        $completadas = (clone $base)->where('status', Booking::STATUS_COMPLETED)->count();
        $pendReembolso = (clone $base)->whereIn('status', [
            Booking::STATUS_PENDING_REFUND,
            Booking::STATUS_PENDING_DEVO,
        ])->count();

        $active = (clone $base)->where('status', '!=', 0);

        $activeTotal = (clone $active)->count();

        $topAreas = (clone $active)
            ->select('comun_area_id', DB::raw('count(*) as total'))
            ->groupBy('comun_area_id')
            ->orderByDesc('total')
            ->with('comunArea:id,name')
            ->take(5)
            ->get()
            ->map(function ($item) use ($activeTotal) {
                return [
                    'name' => $item->comunArea?->name ?? '—',
                    'total' => (int) $item->total,
                    'percentage' => $activeTotal ? round(((int) $item->total / $activeTotal) * 100, 1) : 0,
                ];
            });

        $topRoles = (clone $active)->with('departament')->get()
            ->countBy(fn ($b) => $b->departament?->rent_type_label ?? '—')
            ->sortDesc()
            ->take(5)
            ->map(fn ($total, $name) => [
                'name' => $name,
                'total' => (int) $total,
                'percentage' => $activeTotal ? round(((int) $total / $activeTotal) * 100, 1) : 0,
            ])
            ->values();

        $dayNames = [1 => 'Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
        $dayOrder = ['Lunes' => 0, 'Martes' => 1, 'Miércoles' => 2, 'Jueves' => 3, 'Viernes' => 4, 'Sábado' => 5, 'Domingo' => 6];

        $topDias = (clone $active)
            ->select(DB::raw('DAYOFWEEK(date) as day_num'), DB::raw('count(*) as total'))
            ->whereNotNull('date')
            ->groupBy('day_num')
            ->orderByDesc('total')
            ->get()
            ->map(function ($item) use ($activeTotal, $dayNames) {
                return [
                    'day_name' => $dayNames[(int) $item->day_num] ?? '—',
                    'total' => (int) $item->total,
                    'percentage' => $activeTotal ? round(((int) $item->total / $activeTotal) * 100, 1) : 0,
                ];
            })
            ->sortBy(function ($i) use ($dayOrder) {
                return $dayOrder[$i['day_name']] ?? 99;
            })
            ->values();

        return $this->returnSuccess(200, [
            'total' => $total,
            'canceladas' => $canceladas,
            'pendientes_pago' => $pendientesPago,
            'pendientes_aprob' => $pendientesAprob,
            'exitosas' => $exitosas,
            'completadas' => $completadas,
            'pend_reembolso' => $pendReembolso,
            'top_areas' => $topAreas,
            'top_dias' => $topDias,
            'top_roles' => $topRoles,
        ]);
    }

    public function entriesOuts(Request $request): JsonResponse
    {
        $filters = $this->getEntriesOutsFilters($request);
        $perPage = (int) ($filters['per_page'] ?? 25);

        $query = $this->buildEntriesOutsQuery($filters);

        $summary = [
            'total' => (clone $query)->count(),
            'visits' => (clone $query)->whereNull('airbnb_rent_id')->count(),
            'airbnb' => (clone $query)->whereNotNull('airbnb_rent_id')->count(),
            'in_stay' => (clone $query)->where('status', 2)->count(),
            'departed' => (clone $query)->where('status', 3)->count(),
        ];

        $visits = $query->paginate($perPage);
        $visits->getCollection()->transform(fn (Visit $visit) => $this->mapEntriesOutsVisit($visit));

        return $this->returnSuccess(200, [
            'data' => $visits,
            'summary' => $summary,
            'departments' => $this->getEntriesOutsDepartments(),
        ]);
    }

    public function exportEntriesOuts(Request $request): BinaryFileResponse
    {
        $filters = $this->getEntriesOutsFilters($request);

        $rows = $this->buildEntriesOutsQuery($filters)
            ->get()
            ->map(fn (Visit $visit) => $this->mapEntriesOutsVisit($visit));

        $filename = 'reporte-entradas-salidas-'.now()->format('Y-m-d-His').'.xlsx';

        return Excel::download(new EntriesOutsExport($rows), $filename);
    }

    private function getEntriesOutsFilters(Request $request): array
    {
        $rules = [
            'search' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', 'in:all,visit,airbnb'],
            'status' => ['nullable', 'in:marked,all,1,2,3'],
            'departament_id' => ['nullable', 'integer', 'exists:departaments,id'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ];

        if ($request->filled('date_from')) {
            $rules['date_to'][] = 'after_or_equal:date_from';
        }

        $validated = $request->validate($rules);

        return array_merge([
            'search' => null,
            'type' => 'all',
            'status' => 'marked',
            'departament_id' => null,
            'date_from' => null,
            'date_to' => null,
            'per_page' => 25,
        ], $validated);
    }

    private function getEntriesOutsDepartments(): Collection
    {
        $departmentIds = Visit::query()
            ->whereNotNull('departament_id')
            ->select('departament_id')
            ->distinct();

        return Departament::query()
            ->whereIn('id', $departmentIds)
            ->orderByRaw("CAST(SUBSTRING_INDEX(number, '-', -1) AS UNSIGNED) ASC")
            ->orderBy('number')
            ->get(['id', 'number', 'block'])
            ->map(fn (Departament $departament) => [
                'label' => trim($departament->number.($departament->block ? ' · '.$departament->block : '')),
                'value' => $departament->id,
            ]);
    }

    private function buildEntriesOutsQuery(array $filters): Builder
    {
        $query = Visit::query()
            ->with([
                'departament:id,number,block,type,rent_type,user_id',
                'departament.owner:id,name',
                'creator:id,name',
                'airbnb' => function ($airbnbQuery) {
                    $airbnbQuery->withTrashed()->with([
                        'user' => fn ($userQuery) => $userQuery->withTrashed()->select('id', 'name'),
                        'creator:id,name',
                    ]);
                },
            ]);

        $status = (string) ($filters['status'] ?? 'marked');
        if ($status === 'marked') {
            $query->whereIn('status', [2, 3]);
        } elseif ($status === 'all') {
            $query->whereIn('status', [1, 2, 3]);
        } elseif (in_array($status, ['1', '2', '3'], true)) {
            $query->where('status', (int) $status);
        }

        $type = (string) ($filters['type'] ?? 'all');
        if ($type === 'visit') {
            $query->whereNull('airbnb_rent_id');
        } elseif ($type === 'airbnb') {
            $query->whereNotNull('airbnb_rent_id');
        }

        if (! empty($filters['departament_id'])) {
            $query->where('departament_id', (int) $filters['departament_id']);
        }

        if (! empty($filters['date_from'])) {
            $query->whereDate('arrived_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('arrived_date', '<=', $filters['date_to']);
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function ($subQuery) use ($search) {
                $subQuery->where('fullname', 'like', "%{$search}%")
                    ->orWhere('dni', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhereHas('departament', fn ($departmentQuery) => $departmentQuery->where('number', 'like', "%{$search}%"))
                    ->orWhereHas('airbnb', function ($airbnbQuery) use ($search) {
                        $airbnbQuery->withTrashed()->where(function ($rentQuery) use ($search) {
                            $rentQuery->where('name_to', 'like', "%{$search}%")
                                ->orWhere('id', 'like', "%{$search}%")
                                ->orWhereHas('user', fn ($userQuery) => $userQuery->withTrashed()->where('name', 'like', "%{$search}%"));
                        });
                    });
            });
        }

        return $query
            ->orderByDesc('arrived_date')
            ->orderByDesc('departed_date')
            ->orderByDesc('id');
    }

    private function mapEntriesOutsVisit(Visit $visit): array
    {
        $airbnb = $visit->airbnb;
        $isAirbnb = $visit->airbnb_rent_id !== null;
        $airbnbRange = $airbnb
            ? collect([$airbnb->init_day, $airbnb->end_date])
                ->filter()
                ->map(fn ($date) => Carbon::parse($date)->format('d/m/Y'))
                ->implode(' al ')
            : null;

        return [
            'id' => $visit->id,
            'origin' => $isAirbnb ? 'airbnb' : 'visit',
            'origin_label' => $isAirbnb ? 'Airbnb' : 'Visita',
            'fullname' => $visit->fullname,
            'dni' => $visit->dni,
            'visit_type_label' => $visit->type_label,
            'description' => $visit->description,
            'date' => $visit->date,
            'hour' => $visit->hour,
            'arrived_date' => $visit->arrived_date,
            'departed_date' => $visit->departed_date,
            'status' => (int) $visit->status,
            'status_label' => $visit->status_label,
            'status_color' => $visit->status_color,
            'created_at' => $visit->created_at,
            'creator' => $visit->creator ? [
                'id' => $visit->creator->id,
                'name' => $visit->creator->name,
            ] : null,
            'departament' => $visit->departament ? [
                'id' => $visit->departament->id,
                'number' => $visit->departament->number,
                'block' => $visit->departament->block,
                'type' => $visit->departament->type,
                'type_label' => $visit->departament->type_label,
                'rent_type' => $visit->departament->rent_type,
                'rent_type_label' => $visit->departament->rent_type_label,
                'owner_name' => $visit->departament->owner?->name,
            ] : null,
            'airbnb' => $airbnb ? [
                'id' => $airbnb->id,
                'name_to' => $airbnb->name_to,
                'quantity' => (int) $airbnb->quantity,
                'init_day' => $airbnb->init_day,
                'end_date' => $airbnb->end_date,
                'range_label' => $airbnbRange,
                'status' => (int) $airbnb->status,
                'status_label' => $airbnb->status_label,
                'status_color' => $airbnb->status_color,
                'user' => $airbnb->user ? [
                    'id' => $airbnb->user->id,
                    'name' => $airbnb->user->name,
                ] : null,
                'creator_name' => $airbnb->creator?->name,
            ] : null,
        ];
    }

    public function monthlyPayments(Request $request): JsonResponse
    {
        $year = (int) ($request->query('year', now()->year));
        if ($year < 2000) {
            return $this->returnFail(422, ['message' => 'Año inválido']);
        }

        $userId = (int) $request->query('user_id', 0);

        $departmentsQuery = Departament::with([
            'owner:id,name',
            'peoples.user:id,name',
        ])->where('is_for_test', 0)->where(function ($q) {
            $q->whereNotNull('user_id')
                ->orWhereHas('peoples');
        });

        if ($userId > 0) {
            $departmentsQuery->where(function ($q) use ($userId) {
                $q->where('user_id', $userId)
                    ->orWhereHas('peoples', fn ($p) => $p->where('user_id', $userId)->where('type', Rol::INQUILINO));
            });
        }

        $departments = $departmentsQuery->get()->sortBy(fn ($d) => [$d->type, $d->inter_number])->values();

        $quotas = Quota::where('year', $year)
            ->whereIn('departament_id', $departments->pluck('id'))
            ->get(['id', 'departament_id', 'month', 'amount', 'maintenance_amount', 'water_amount', 'status', 'due_date', 'year']);

        $quotasByDept = $quotas->groupBy('departament_id');

        $months = [
            1 => ['label' => 'Ene', 'name' => 'Enero'],
            2 => ['label' => 'Feb', 'name' => 'Febrero'],
            3 => ['label' => 'Mar', 'name' => 'Marzo'],
            4 => ['label' => 'Abr', 'name' => 'Abril'],
            5 => ['label' => 'May', 'name' => 'Mayo'],
            6 => ['label' => 'Jun', 'name' => 'Junio'],
            7 => ['label' => 'Jul', 'name' => 'Julio'],
            8 => ['label' => 'Ago', 'name' => 'Agosto'],
            9 => ['label' => 'Sep', 'name' => 'Septiembre'],
            10 => ['label' => 'Oct', 'name' => 'Octubre'],
            11 => ['label' => 'Nov', 'name' => 'Noviembre'],
            12 => ['label' => 'Dic', 'name' => 'Diciembre'],
        ];

        $creditByQuota = $this->creditAppliedByQuotaId($year, $departments->pluck('id')->all());

        $data = $departments->map(function ($dept) use ($quotasByDept, $months, $creditByQuota) {
            $deptQuotas = $quotasByDept->get($dept->id, collect());
            $deptQuotasByMonth = $deptQuotas->keyBy('month');

            $responsible = $dept->owner?->name;
            if (! $responsible) {
                $tenant = $dept->peoples->first();
                $responsible = $tenant?->user?->name;
            }

            $monthData = [];
            foreach ($months as $monthNum => $monthInfo) {
                $quota = $deptQuotasByMonth->get($monthNum);
                if (! $quota) {
                    $monthData[$monthNum] = null;

                    continue;
                }

                $credit = round((float) ($creditByQuota[$quota->id] ?? 0), 2);
                $gross = (float) $quota->amount;

                $monthData[$monthNum] = [
                    'quota_id' => $quota->id,
                    'amount' => max(0, round($gross - $credit, 2)),
                    'gross_amount' => round($gross, 2),
                    'credit_applied' => $credit,
                    'maintenance_amount' => (float) $quota->maintenance_amount,
                    'water_amount' => (float) $quota->water_amount,
                    'status' => (int) $quota->status,
                ];
            }

            return [
                'departament_id' => $dept->id,
                'number' => $dept->number,
                'inter_number' => $dept->inter_number,
                'block' => $dept->block,
                'type' => $dept->type,
                'type_label' => $dept->type_label,
                'responsible' => $responsible ?? '—',
                'months' => $monthData,
            ];
        });

        $totals = $this->buildMonthlyPaymentsTotals($data, $months);

        return $this->returnSuccess(200, [
            'year' => $year,
            'months' => $months,
            'departments' => $data,
            'totals' => $totals,
        ]);
    }

    /**
     * Saldo a favor (crédito) ya consumido por cada cuota, para descontarlo
     * del monto mostrado en el reporte de pagos mensuales.
     *
     * CreditTransaction guarda pay_id y departament_id pero no quota_id en el
     * flujo consolidado, asi que se atribuye via las cuotas del pago.
     *
     * @param  array<int>  $deptIds
     * @return array<int, float> quota_id => monto acreditado
     */
    private function creditAppliedByQuotaId(int $year, array $deptIds): array
    {
        if ($deptIds === []) {
            return [];
        }

        $txns = CreditTransaction::where('type', CreditTransaction::TYPE_APPLIED)
            ->whereIn('departament_id', $deptIds)
            ->whereHas('pay.quotas', function ($q) use ($year) {
                $q->where('year', $year);
            })
            ->with('pay.quotas:id,departament_id')
            ->get();

        $creditByQuota = [];
        foreach ($txns as $txn) {
            $quotaIds = $txn->pay?->quotas
                ->where('departament_id', $txn->departament_id)
                ->pluck('id')
                ->all();

            if ($quotaIds === []) {
                continue;
            }

            // Un mismo pago puede cubrir varias cuotas del mismo depto: reparte
            // proporcionalmente (en la practica es 1 cuota por pago/depto).
            $share = round((float) $txn->amount / count($quotaIds), 2);
            foreach ($quotaIds as $quotaId) {
                $creditByQuota[$quotaId] = round(
                    ($creditByQuota[$quotaId] ?? 0) + $share,
                    2
                );
            }
        }

        return $creditByQuota;
    }

    /**
     * Totales por mes (cobrado/pendiente/vencido/total) sobre montos netos.
     *
     * @param  iterable<int, array{months: array}>  $data
     * @param  array<int, array{label: string, name: string}>  $months
     * @return array<int, array{amount: float, paid: float, pending: float, overdue: float}>
     */
    private function buildMonthlyPaymentsTotals(iterable $data, array $months): array
    {
        $totals = [];
        foreach ($months as $monthNum => $monthInfo) {
            $amount = 0;
            $paid = 0;
            $pending = 0;
            $overdue = 0;
            foreach ($data as $row) {
                $m = $row['months'][$monthNum] ?? null;
                if (! $m) {
                    continue;
                }
                $amount += $m['amount'];
                if ($m['status'] === 3) {
                    $paid += $m['amount'];
                } elseif ($m['status'] === 4) {
                    $overdue += $m['amount'];
                } else {
                    $pending += $m['amount'];
                }
            }
            $totals[$monthNum] = [
                'amount' => round($amount, 2),
                'paid' => round($paid, 2),
                'pending' => round($pending, 2),
                'overdue' => round($overdue, 2),
            ];
        }

        return $totals;
    }

    private function getValidatedFilters(Request $request): array
    {
        $validFilters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'integer', 'in:-1,0,1,2,3,4,5,6'],
            'rol_id' => ['nullable', 'integer', 'in:-1,2,3,5'],
            'area_id' => ['nullable', 'integer', 'exists:comun_areas,id'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'sort_by' => ['nullable', 'string', 'in:created_at,date,status,amount'],
            'sort_dir' => ['nullable', 'string', 'in:asc,desc'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
            'include_cancelled' => ['nullable', 'boolean'],
        ]);

        return array_merge([
            'search' => null,
            'status' => -1,
            'rol_id' => -1,
            'area_id' => null,
            'date_from' => null,
            'date_to' => null,
            'sort_by' => 'created_at',
            'sort_dir' => 'desc',
            'per_page' => 25,
            'include_cancelled' => false,
        ], $validFilters);
    }

    public function delinquents(Request $request): JsonResponse
    {
        $perPage = (int) $request->query('per_page', 15);
        $search = $request->query('search');

        $roleExcluded = [Rol::ADMIN, Rol::SUPER_ADMIN, Rol::TRABAJADOR];

        // 1. Overdue quotas grouped by responsible, only >= 2 distinct months (moroso rule)
        $grouped = $this->buildOverdueDelinquentGroups($roleExcluded);

        // 3. Moroso users who are NOT already in the grouped overdue quotas
        $overdueUserIds = $grouped->pluck('user_id')->filter()->unique()->values()->all();

        $morosoExtra = User::where('status', 2)
            ->whereNotIn('rol_id', $roleExcluded)
            ->whereNotIn('id', $overdueUserIds)
            ->with(['unitsWithoutTest:id,number,user_id', 'departmentsInquilino.departament:id,number'])
            ->get(['id', 'name', 'email', 'phone', 'dni', 'status', 'rol_id'])
            ->map(function ($user) {
                $departments = $user->unitsWithoutTest->pluck('number')->merge(
                    $user->departmentsInquilino->pluck('departament.number')
                )->filter()->unique()->values();

                return [
                    'type' => 'user_status',
                    'user_id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'dni' => $user->dni,
                    'role_id' => $user->rol_id,
                    'role_label' => $this->roleLabel($user->rol_id),
                    'status_label' => 'Moroso (estado usuario)',
                    'departments' => $departments,
                    'total_debt' => 0,
                    'quotas_count' => 0,
                    'quotas' => [],
                ];
            });

        // 4. Merge: overdue groups + moroso-only users
        $all = $grouped->values()->concat($morosoExtra);

        // 5. Merge entries with same user_id (moroso + has overdue quotas)
        $all = $all->groupBy('user_id')
            ->map(function ($group) {
                $first = $group->first();
                $types = $group->pluck('type')->unique()->values()->all();

                return [
                    'user_id' => $first['user_id'],
                    'responsible_user_id' => $first['responsible_user_id'] ?? $first['user_id'],
                    'name' => $first['name'],
                    'email' => $first['email'],
                    'phone' => $first['phone'],
                    'dni' => $first['dni'],
                    'role_id' => $first['role_id'] ?? null,
                    'role_label' => $first['role_label'] ?? null,
                    'types' => $types,
                    'departments' => $group->pluck('departments')->flatten()->unique()->values()->all(),
                    'total_debt' => round((float) $group->sum('total_debt'), 2),
                    'quotas_count' => $group->sum('quotas_count'),
                    'quotas' => $group->pluck('quotas')->flatten(1)->values()->all(),
                ];
            })
            ->values();

        // 6. Search filter
        if ($search) {
            $searchLower = strtolower($search);
            $all = $all->filter(function ($row) use ($searchLower) {
                $nameMatch = str_contains(strtolower($row['name'] ?? ''), $searchLower);
                $deptMatch = collect($row['departments'] ?? [])
                    ->contains(fn ($d) => str_contains(strtolower($d), $searchLower));
                $dniMatch = str_contains(strtolower($row['dni'] ?? ''), $searchLower);

                return $nameMatch || $deptMatch || $dniMatch;
            })->values();
        }

        // 7. Paginate
        $total = $all->count();
        $currentPage = (int) $request->query('page', 1);
        $items = $all->slice(($currentPage - 1) * $perPage, $perPage)->values();

        $paginator = new LengthAwarePaginator(
            $items,
            $total,
            $perPage,
            $currentPage,
            ['path' => $request->url()]
        );

        return $this->returnSuccess(200, $paginator);
    }

    public function sendReminderDelinquents(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! in_array($user->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN])) {
            return $this->returnFail(403, 'No autorizado');
        }

        $validated = $request->validate([
            'user_ids' => ['required', 'array', 'min:1'],
            'user_ids.*' => ['integer', 'exists:users,id'],
            'message' => ['nullable', 'string', 'max:500'],
        ]);

        $delinquentUsers = User::whereIn('id', $validated['user_ids'])
            ->whereNotIn('rol_id', [Rol::ADMIN, Rol::SUPER_ADMIN, Rol::TRABAJADOR])
            ->get(['id', 'name', 'email', 'phone']);

        $sent = 0;
        $failed = 0;
        $skipped = 0;

        foreach ($delinquentUsers as $delinquent) {
            try {
                $overdueQuotas = Quota::pastDue()
                    ->whereHas('departament', function ($q) use ($delinquent) {
                        $q->where(function ($q2) use ($delinquent) {
                            $q2->where('user_id', $delinquent->id)
                                ->orWhereHas('peoples', fn ($p) => $p->where('user_id', $delinquent->id)->where('type', Rol::INQUILINO));
                        });
                    })
                    ->with('departament')
                    ->get();

                // Misma regla de morosidad: 2 o mas meses distintos vencidos
                if (! Quota::hasMorosoDebt($overdueQuotas)) {
                    $skipped++;

                    continue;
                }

                $totalDebt = $overdueQuotas->sum('amount');
                $quotasCount = $overdueQuotas->count();
                $oldestDue = $overdueQuotas->min('due_date');
                $periodsCount = Quota::distinctPeriodsCount($overdueQuotas);

                $defaultMessage = "Estimado {$delinquent->name},\n\n";
                $defaultMessage .= "Le recordamos que tiene {$quotasCount} cuota(s) vencida(s) en {$periodsCount} meses distintos.\n";
                $defaultMessage .= 'Deuda total: S/ '.number_format($totalDebt, 2)."\n";
                $defaultMessage .= 'Cuota más antigua: '.Carbon::parse($oldestDue)->format('d/m/Y')."\n\n";
                $defaultMessage .= "Por favor regularice su situación a la brevedad.\n\n";
                $defaultMessage .= 'Administración EDF';

                $message = $validated['message'] ?? $defaultMessage;
                $delinquent->notify(new RealtimeNotification(
                    title: 'Recordatorio de cuotas pendientes',
                    message: $message,
                    url: '/client/balance/list',
                    meta: [
                        'type' => 'delinquent_reminder',
                        'total_debt' => $totalDebt,
                        'quotas_count' => $quotasCount,
                    ],
                ));

                $sent++;
            } catch (\Throwable $e) {
                $failed++;
                Log::error("Error enviando recordatorio a usuario {$delinquent->id}: ".$e->getMessage());
            }
        }

        return $this->returnSuccess(200, [
            'sent' => $sent,
            'failed' => $failed,
            'skipped' => $skipped,
            'message' => "Recordatorios enviados: {$sent}. Fallidos: {$failed}. Omitidos (no cumplen 2+ meses): {$skipped}.",
        ]);
    }

    public function delinquentsMetrics(): JsonResponse
    {
        $roleExcluded = [Rol::ADMIN, Rol::SUPER_ADMIN, Rol::TRABAJADOR];

        // Only users with overdue quotas spanning >= 2 distinct months (moroso rule)
        $grouped = $this->buildOverdueDelinquentGroups($roleExcluded);

        $totalOverdue = $grouped->sum('quotas_count');
        $totalDebt = $grouped->sum('total_debt');

        // Count unique delinquent users:
        // 1) Users flagged as moroso (status=2)
        // 2) Users qualifying via overdue quotas in >= 2 distinct months
        $qualifyingIds = $grouped->pluck('user_id')->filter()->unique()->values()->all();

        $uniqueDelinquents = User::where(function ($q) use ($roleExcluded) {
            $q->where('status', 2)
                ->whereNotIn('rol_id', $roleExcluded);
        })
            ->orWhereIn('id', $qualifyingIds)
            ->count();

        return $this->returnSuccess(200, [
            'total_delinquents' => $uniqueDelinquents,
            'total_debt' => round($totalDebt, 2),
            'total_overdue_quotas' => $totalOverdue,
        ]);
    }

    /**
     * Cuotas vencidas (status 1/4, due_date < hoy) agrupadas por responsable,
     * conservando solo los usuarios que deben en 2 o mas meses distintos
     * (mismo criterio de morosidad que CheckUserMorosos).
     */
    private function buildOverdueDelinquentGroups(array $roleExcluded): Collection
    {
        $overdueQuotas = Quota::pastDue()
            ->whereHas('departament.owner', function ($q) use ($roleExcluded) {
                $q->whereNotIn('rol_id', $roleExcluded);
            })
            ->with(['departament.owner:id,name,email,phone,dni,rol_id', 'responsiblePivot.user:id,name,email,phone,dni,rol_id'])
            ->get();

        return $overdueQuotas
            ->groupBy(fn ($quota) => $this->getResponsibleUserId($quota))
            ->filter(fn ($quotas, $userId) => $userId && Quota::hasMorosoDebt($quotas))
            ->map(function ($quotas, $userId) {
                $responsibleUser = $this->getResponsibleUser($quotas->first());
                $departments = $quotas->pluck('departament.number')->unique()->values();
                $totalAmount = $quotas->sum('amount');
                $oldestDueDate = $quotas->min('due_date');

                $quotasDetail = $quotas->map(function ($q) {
                    $responsible = $this->getResponsibleUser($q);

                    return [
                        'id' => $q->id,
                        'department' => $q->departament->number,
                        'amount' => (float) $q->amount,
                        'due_date' => $q->due_date,
                        'month' => $q->month,
                        'month_label' => $q->month_label,
                        'tenant_pays_quota' => $q->departament->tenant_pays_quota ?? false,
                        'payment_responsible_name' => $responsible?->name ?? 'Sin asignar',
                        'payment_responsible_role' => ($q->departament->tenant_pays_quota ?? false) ? 'Inquilino' : 'Propietario',
                    ];
                })->values()->all();

                return [
                    'type' => 'overdue_quotas',
                    'user_id' => $responsibleUser?->id,
                    'responsible_user_id' => $responsibleUser?->id,
                    'name' => $responsibleUser?->name ?? 'Sin responsable',
                    'email' => $responsibleUser?->email,
                    'phone' => $responsibleUser?->phone,
                    'dni' => $responsibleUser?->dni,
                    'role_id' => $responsibleUser?->rol_id,
                    'role_label' => $this->roleLabel($responsibleUser?->rol_id),
                    'status_label' => 'Cuotas vencidas en 2+ meses',
                    'departments' => $departments,
                    'total_debt' => round($totalAmount, 2),
                    'oldest_due_date' => $oldestDueDate,
                    'quotas_count' => $quotas->count(),
                    'quotas' => $quotasDetail,
                ];
            });
    }

    private function getResponsibleUserId(Quota $quota): ?int
    {
        $tenantPays = $quota->departament->tenant_pays_quota ?? false;
        if ($tenantPays && $quota->responsiblePivot?->user_id) {
            return $quota->responsiblePivot->user_id;
        }

        return $quota->departament?->user_id;
    }

    private function roleLabel($rolId): ?string
    {
        $rolId = $rolId !== null ? (int) $rolId : null;

        return match ($rolId) {
            Rol::ADMIN => Rol::ADMIN_NAME,
            Rol::PROPIETARIO => Rol::PROPIETARIO_NAME,
            Rol::INQUILINO => Rol::INQUILINO_NAME,
            Rol::FAMILIAR => Rol::FAMILIAR_NAME,
            Rol::AIRBNB => Rol::AIRBNB_NAME,
            Rol::TRABAJADOR => Rol::TRABAJADOR_NAME,
            Rol::PARCIAL => Rol::PARCIAL_NAME,
            Rol::SUPER_ADMIN => Rol::SUPER_ADMIN_NAME,
            default => null,
        };
    }

    private function getResponsibleUser(Quota $quota)
    {
        $tenantPays = $quota->departament->tenant_pays_quota ?? false;
        if ($tenantPays) {
            $user = $quota->responsiblePivot?->user;
            if ($user) {
                return $user;
            }
        }

        return $quota->departament?->owner;
    }

    public function exportDelinquents(Request $request): BinaryFileResponse
    {
        $data = $this->getDelinquentsData($request);

        $filename = 'reporte-morosos-'.now()->format('Y-m-d-His').'.xlsx';

        return Excel::download(new DelinquentsExport($data), $filename);
    }

    private function getDelinquentsData(Request $request)
    {
        $search = $request->query('search');

        $roleExcluded = [Rol::ADMIN, Rol::SUPER_ADMIN, Rol::TRABAJADOR];

        $grouped = $this->buildOverdueDelinquentGroups($roleExcluded);

        $overdueUserIds = $grouped->pluck('user_id')->filter()->unique()->values()->all();

        $morosoExtra = User::where('status', 2)
            ->whereNotIn('rol_id', $roleExcluded)
            ->whereNotIn('id', $overdueUserIds)
            ->with(['units:id,number,user_id', 'departmentsInquilino.departament:id,number'])
            ->get(['id', 'name', 'email', 'phone', 'dni', 'status', 'rol_id'])
            ->map(function ($user) {
                $departments = $user->units->pluck('number')->merge(
                    $user->departmentsInquilino->pluck('departament.number')
                )->filter()->unique()->values();

                return [
                    'type' => 'user_status',
                    'user_id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'dni' => $user->dni,
                    'role_id' => $user->rol_id,
                    'role_label' => $this->roleLabel($user->rol_id),
                    'status_label' => 'Moroso (estado usuario)',
                    'departments' => $departments,
                    'total_debt' => 0,
                    'quotas_count' => 0,
                    'quotas' => [],
                ];
            });

        $all = $grouped->values()->concat($morosoExtra);

        $all = $all->groupBy('user_id')
            ->map(function ($group) {
                $first = $group->first();
                $types = $group->pluck('type')->unique()->values()->all();

                return [
                    'user_id' => $first['user_id'],
                    'responsible_user_id' => $first['responsible_user_id'] ?? $first['user_id'],
                    'name' => $first['name'],
                    'email' => $first['email'],
                    'phone' => $first['phone'],
                    'dni' => $first['dni'],
                    'role_id' => $first['role_id'] ?? null,
                    'role_label' => $first['role_label'] ?? null,
                    'types' => $types,
                    'departments' => $group->pluck('departments')->flatten()->unique()->values()->all(),
                    'total_debt' => round((float) $group->sum('total_debt'), 2),
                    'quotas_count' => $group->sum('quotas_count'),
                    'quotas' => $group->pluck('quotas')->flatten(1)->values()->all(),
                ];
            })
            ->values();

        if ($search) {
            $searchLower = strtolower($search);
            $all = $all->filter(function ($row) use ($searchLower) {
                $nameMatch = str_contains(strtolower($row['name'] ?? ''), $searchLower);
                $deptMatch = collect($row['departments'] ?? [])
                    ->contains(fn ($d) => str_contains(strtolower($d), $searchLower));
                $dniMatch = str_contains(strtolower($row['dni'] ?? ''), $searchLower);

                return $nameMatch || $deptMatch || $dniMatch;
            })->values();
        }

        return $all;
    }

    private const MONTH_LABELS = [
        1 => 'Ene', 2 => 'Feb', 3 => 'Mar', 4 => 'Abr', 5 => 'May', 6 => 'Jun',
        7 => 'Jul', 8 => 'Ago', 9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dic',
    ];

    private const MONTH_NAMES = [
        1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril', 5 => 'Mayo', 6 => 'Junio',
        7 => 'Julio', 8 => 'Agosto', 9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre',
    ];

    public function expenseMatrix(Request $request): JsonResponse
    {
        $year = (int) $request->query('year', now()->year);
        if ($year < 2000) {
            return $this->returnFail(422, ['message' => 'Año inválido']);
        }

        $expenses = Expense::with(['provider:id,name', 'serviceCategory:id,name', 'monthlyBill:id,month,year'])
            ->whereYear('issue_date', $year)
            ->orderBy('provider_id')
            ->orderBy('issue_date')
            ->get();

        $providers = Provider::pluck('name', 'id');

        $data = $expenses->map(function ($expense) use ($providers) {
            $month = $expense->monthlyBill ? (int) $expense->monthlyBill->month : null;
            $year = $expense->monthlyBill ? (int) $expense->monthlyBill->year : null;

            return [
                'id' => $expense->id,
                'provider_id' => $expense->provider_id,
                'provider_name' => $providers[$expense->provider_id] ?? 'Desconocido',
                'category' => $expense->serviceCategory?->name ?? '—',
                'month' => $month,
                'month_label' => $month ? self::MONTH_NAMES[$month] ?? '—' : '—',
                'month_short' => $month ? self::MONTH_LABELS[$month] ?? '—' : '—',
                'year' => $year,
                'invoice_number' => $expense->invoice_number ?? '—',
                'amount' => (float) $expense->amount,
                'status' => (int) $expense->status,
                'status_label' => $expense->status_label,
                'description' => $expense->description ?? '—',
                'monthly_bill_id' => $expense->monthly_bill_id,
                'expense_type' => (int) $expense->expense_type,
                'expense_type_label' => $expense->expense_type_label,
            ];
        });

        $totals = [
            'total' => round($expenses->sum('amount'), 2),
            'paid' => round($expenses->where('status', 3)->sum('amount'), 2),
            'pending' => round($expenses->whereIn('status', [1, 2])->sum('amount'), 2),
            'count' => $expenses->count(),
            'paid_count' => $expenses->where('status', 3)->count(),
            'pending_count' => $expenses->whereIn('status', [1, 2])->count(),
        ];

        return $this->returnSuccess(200, [
            'year' => $year,
            'expenses' => $data,
            'totals' => $totals,
        ]);
    }

    public function paymentsReport(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->get('per_page', 15), 1), 100);

        $query = Pay::with(['user', 'quotas.departament', 'payMethod'])
            ->where('pays.type', 1);

        // Filtros de fecha
        if ($request->filled('date_from')) {
            $dateFrom = Carbon::createFromFormat('d/m/Y', $request->get('date_from'))->format('Y-m-d');
            $query->whereDate('pay_date', '>=', $dateFrom);
        }
        if ($request->filled('date_to')) {
            $dateTo = Carbon::createFromFormat('d/m/Y', $request->get('date_to'))->format('Y-m-d');
            $query->whereDate('pay_date', '<=', $dateTo);
        }

        // Filtro por búsqueda (nombre de usuario o número de departamento)
        if ($request->filled('search')) {
            $search = $request->get('search');
            $query->where(function ($q) use ($search) {
                $q->whereHas('user', fn ($uq) => $uq->where('name', 'like', '%'.$search.'%'))
                    ->orWhereHas('quotas.departament', fn ($dq) => $dq->where('number', 'like', '%'.$search.'%'));
            });
        }

        // Filtro por status
        if ($request->filled('status') && intval($request->status) !== -1) {
            $query->where('status', intval($request->status));
        }

        // Ordenamiento dinámico por columna
        $sortBy = $request->get('sort_by', 'pay_date');
        $sortDir = $request->get('sort_dir') === 'asc' ? 'asc' : 'desc';

        if ($sortBy === 'dept_number') {
            $deptSub = DB::raw('(SELECT d.number FROM pay_quota pq INNER JOIN quotas q ON q.id = pq.quota_id INNER JOIN departaments d ON d.id = q.departament_id WHERE pq.pay_id = pays.id ORDER BY d.number DESC LIMIT 1)');
            $query->orderBy($deptSub, $sortDir)->orderBy('pays.id', $sortDir);
        } elseif ($sortBy === 'month') {
            $monthSub = DB::raw('(SELECT MIN(q.month) FROM pay_quota pq INNER JOIN quotas q ON q.id = pq.quota_id WHERE pq.pay_id = pays.id)');
            $query->orderBy($monthSub, $sortDir)->orderBy('pays.id', $sortDir);
        } else {
            $validSortFields = ['pay_date', 'amount', 'status'];
            $safeSortBy = in_array($sortBy, $validSortFields) ? $sortBy : 'pay_date';
            $query->orderBy($safeSortBy, $sortDir)->orderBy('id', $sortDir);
        }

        $pays = $query->paginate($perPage);

        // Métricas sobre el mismo filtro (sin paginación)
        $metricsQuery = Pay::where('pays.type', 1);

        if ($request->filled('date_from')) {
            $metricsQuery->whereDate('pay_date', '>=', Carbon::createFromFormat('d/m/Y', $request->get('date_from'))->format('Y-m-d'));
        }
        if ($request->filled('date_to')) {
            $metricsQuery->whereDate('pay_date', '<=', Carbon::createFromFormat('d/m/Y', $request->get('date_to'))->format('Y-m-d'));
        }
        if ($request->filled('search')) {
            $search = $request->get('search');
            $metricsQuery->where(function ($q) use ($search) {
                $q->whereHas('user', fn ($uq) => $uq->where('name', 'like', '%'.$search.'%'))
                    ->orWhereHas('quotas.departament', fn ($dq) => $dq->where('number', 'like', '%'.$search.'%'));
            });
        }
        if ($request->filled('status') && intval($request->status) !== -1) {
            $metricsQuery->where('status', intval($request->status));
        }

        $metrics = [
            'total_amount' => round((float) $metricsQuery->sum('amount'), 2),
            'total_count' => $metricsQuery->count(),
            'approved_count' => (clone $metricsQuery)->where('status', 2)->count(),
            'pending_count' => (clone $metricsQuery)->where('status', 1)->count(),
            'rejected_count' => (clone $metricsQuery)->where('status', 3)->count(),
        ];

        return $this->returnSuccess(200, [
            'data' => $pays->items(),
            'metrics' => $metrics,
            'meta' => [
                'current_page' => $pays->currentPage(),
                'last_page' => $pays->lastPage(),
                'total' => $pays->total(),
                'per_page' => $pays->perPage(),
            ],
        ]);
    }

    public function exportPayments(Request $request)
    {
        $filters = [
            'date_from' => $request->get('date_from'),
            'date_to' => $request->get('date_to'),
            'search' => $request->get('search'),
            'status' => $request->get('status'),
        ];

        return Excel::download(new PaymentsExport($filters), 'reporte-pagos.xlsx');
    }

    public function exportMonthlyPayments(Request $request): BinaryFileResponse
    {
        $year = (int) $request->query('year', now()->year);
        $userId = (int) $request->query('user_id', 0);

        $departmentsQuery = Departament::with([
            'availableOwner:id,name',
            'peoples.user:id,name',
        ])->where('id', '>', 7)->where(function ($q) {
            $q->whereNotNull('user_id')
                ->orWhereHas('peoples');
        });

        if ($userId > 0) {
            $departmentsQuery->where(function ($q) use ($userId) {
                $q->where('user_id', $userId)
                    ->orWhereHas('peoples', fn ($p) => $p->where('user_id', $userId)->where('type', Rol::INQUILINO));
            });
        }

        $departments = $departmentsQuery->get()->sortBy(fn ($d) => [$d->type, $d->inter_number])->values();

        $quotas = Quota::where('year', $year)
            ->whereIn('departament_id', $departments->pluck('id'))
            ->get(['id', 'departament_id', 'month', 'amount', 'maintenance_amount', 'water_amount', 'status', 'due_date', 'year']);

        $quotasByDept = $quotas->groupBy('departament_id');

        $months = [
            1 => ['label' => 'Ene', 'name' => 'Enero'],
            2 => ['label' => 'Feb', 'name' => 'Febrero'],
            3 => ['label' => 'Mar', 'name' => 'Marzo'],
            4 => ['label' => 'Abr', 'name' => 'Abril'],
            5 => ['label' => 'May', 'name' => 'Mayo'],
            6 => ['label' => 'Jun', 'name' => 'Junio'],
            7 => ['label' => 'Jul', 'name' => 'Julio'],
            8 => ['label' => 'Ago', 'name' => 'Agosto'],
            9 => ['label' => 'Sep', 'name' => 'Septiembre'],
            10 => ['label' => 'Oct', 'name' => 'Octubre'],
            11 => ['label' => 'Nov', 'name' => 'Noviembre'],
            12 => ['label' => 'Dic', 'name' => 'Diciembre'],
        ];

        $creditByQuota = $this->creditAppliedByQuotaId($year, $departments->pluck('id')->all());

        $data = $departments->map(function ($dept) use ($quotasByDept, $months, $creditByQuota) {
            $deptQuotas = $quotasByDept->get($dept->id, collect());
            $deptQuotasByMonth = $deptQuotas->keyBy('month');

            $responsible = $dept->owner?->name;
            if (! $responsible) {
                $tenant = $dept->peoples->first();
                $responsible = $tenant?->user?->name;
            }

            $monthData = [];
            foreach ($months as $monthNum => $monthInfo) {
                $quota = $deptQuotasByMonth->get($monthNum);
                if (! $quota) {
                    $monthData[$monthNum] = null;

                    continue;
                }

                $credit = round((float) ($creditByQuota[$quota->id] ?? 0), 2);
                $gross = (float) $quota->amount;

                $monthData[$monthNum] = [
                    'quota_id' => $quota->id,
                    'amount' => max(0, round($gross - $credit, 2)),
                    'gross_amount' => round($gross, 2),
                    'credit_applied' => $credit,
                    'maintenance_amount' => (float) $quota->maintenance_amount,
                    'water_amount' => (float) $quota->water_amount,
                    'status' => (int) $quota->status,
                ];
            }

            return [
                'departament_id' => $dept->id,
                'number' => $dept->number,
                'inter_number' => $dept->inter_number,
                'block' => $dept->block,
                'type' => $dept->type,
                'type_label' => $dept->type_label,
                'responsible' => $responsible ?? '—',
                'months' => $monthData,
            ];
        });

        $totals = $this->buildMonthlyPaymentsTotals($data, $months);

        return Excel::download(new MonthlyPaymentsExport($data->toArray(), $totals, $year), 'reporte-cuotas-mensuales-'.$year.'.xlsx');
    }

    public function userQuotas(Request $request): JsonResponse
    {
        $year = (int) $request->query('year', now()->year);
        $month = (int) $request->query('month', now()->month);
        $search = trim((string) $request->query('search', ''));

        if ($year < 2000 || $month < 1 || $month > 12) {
            return $this->returnFail(422, ['message' => 'Año o mes inválido']);
        }

        return $this->returnSuccess(200, $this->buildUserQuotasReport($year, $month, $search));
    }

    public function exportUserQuotas(Request $request): BinaryFileResponse
    {
        $year = (int) $request->query('year', now()->year);
        $month = (int) $request->query('month', now()->month);
        $search = trim((string) $request->query('search', ''));

        if ($year < 2000 || $month < 1 || $month > 12) {
            abort(422, 'Año o mes inválido');
        }

        $report = $this->buildUserQuotasReport($year, $month, $search);

        return Excel::download(
            new UserQuotasExport($report['rows'], $report['totals'], $year, $month),
            'reporte-cuotas-usuario-'.$month.'-'.$year.'.xlsx'
        );
    }

    /**
     * Cuotas de un mes agrupadas por usuario (propietario con respaldo de inquilino).
     * Una fila por usuario con sus unidades: DPT (tipos 1 y 4), EST (2) y DPO (3).
     */
    private function buildUserQuotasReport(int $year, int $month, string $search): array
    {
        $departments = Departament::with([
            'owner:id,name',
            'peoples.user:id,name',
        ])->where('is_for_test', 0)->where(function ($q) {
            $q->whereNotNull('user_id')
                ->orWhereHas('peoples');
        })->get(['id', 'number', 'type', 'user_id', 'participation_percentage']);

        $unitIds = $departments->pluck('id')->all();

        $quotasByDept = Quota::where('year', $year)
            ->where('month', $month)
            ->whereIn('departament_id', $unitIds)
            ->get(['id', 'departament_id', 'maintenance_amount', 'water_amount', 'extra_amount'])
            ->groupBy('departament_id');

        $consumptionByDept = WaterReading::where('month', $month)
            ->where('year', $year)
            ->where('is_common', false)
            ->whereIn('departament_id', $unitIds)
            ->get(['departament_id', 'previous_reading', 'current_reading'])
            ->groupBy('departament_id')
            ->map(fn ($rows) => round((float) $rows->sum('consumption'), 3));

        $appliedCreditByDept = CreditTransaction::where('type', CreditTransaction::TYPE_APPLIED)
            ->whereIn('departament_id', $unitIds)
            ->whereHas('pay.quotas', function ($q) use ($month, $year) {
                $q->where('month', $month)->where('year', $year);
            })
            ->get(['departament_id', 'amount'])
            ->groupBy('departament_id')
            ->map(fn ($rows) => round((float) $rows->sum('amount'), 2));

        $availableCreditByDept = (new CreditService)->getBalanceForDepartments($unitIds, $month, $year)['detail'];

        $groups = [];
        foreach ($departments as $dept) {
            $owner = $dept->owner;
            if ($owner) {
                $key = (int) $owner->id;
                $name = $owner->name;
            } else {
                $tenant = $dept->peoples->first()?->user;
                $key = $tenant ? (int) $tenant->id : 'dept-'.$dept->id;
                $name = $tenant?->name ?? '—';
            }

            $group = $groups[$key] ?? [
                'user_id' => $key,
                'user_name' => $name,
                'dpts' => [],
                'ests' => [],
                'dpos' => [],
                'dpt_pct' => 0.0,
                'est_pct' => 0.0,
                'dpo_pct' => 0.0,
                'water_consumption' => 0.0,
                'water_in_quotas' => 0.0,
                'maintenance' => 0.0,
                'extra' => 0.0,
                'discount' => 0.0,
            ];

            $type = (int) $dept->type;
            $unit = [
                'n' => strtoupper((string) $dept->number),
                't' => $type,
                'i' => (int) $dept->inter_number,
            ];
            $pct = (float) ($dept->participation_percentage ?? 0);

            if ($type === Departament::TYPE_ESTACIONAMIENTO) {
                $group['ests'][] = $unit;
                $group['est_pct'] += $pct;
            } elseif ($type === Departament::TYPE_DEPOSITO) {
                $group['dpos'][] = $unit;
                $group['dpo_pct'] += $pct;
            } else {
                // Tipos 1 (Departamento) y 4 (Lavandería) van en la columna DPT
                $group['dpts'][] = $unit;
                $group['dpt_pct'] += $pct;
            }

            $deptQuotas = $quotasByDept->get($dept->id, collect());
            $group['water_in_quotas'] += (float) $deptQuotas->sum('water_amount');
            $group['maintenance'] += (float) $deptQuotas->sum('maintenance_amount');
            $group['extra'] += (float) $deptQuotas->sum('extra_amount');
            $group['water_consumption'] += (float) $consumptionByDept->get($dept->id, 0.0);
            $group['discount'] += (float) ($appliedCreditByDept->get($dept->id, 0.0)
                + ($availableCreditByDept[$dept->id] ?? 0.0));

            $groups[$key] = $group;
        }

        $rows = [];
        foreach ($groups as $group) {
            $firstUnit = $this->sortUnits(array_merge($group['dpts'], $group['ests'], $group['dpos']))[0] ?? null;
            $group['sort_type'] = (int) ($firstUnit['t'] ?? 0);
            $group['sort_inter'] = (int) ($firstUnit['i'] ?? 0);
            $group['dpts'] = implode(', ', array_column($this->sortUnits($group['dpts']), 'n'));
            $group['ests'] = implode(', ', array_column($this->sortUnits($group['ests']), 'n'));
            $group['dpos'] = implode(', ', array_column($this->sortUnits($group['dpos']), 'n'));
            $group['dpt_pct'] = round($group['dpt_pct'], 5);
            $group['est_pct'] = round($group['est_pct'], 5);
            $group['dpo_pct'] = round($group['dpo_pct'], 5);
            $group['pct_total'] = round($group['dpt_pct'] + $group['est_pct'] + $group['dpo_pct'], 5);
            $group['water_consumption'] = round($group['water_consumption'], 3);
            $group['water_in_quotas'] = round($group['water_in_quotas'], 2);
            $group['maintenance'] = round($group['maintenance'], 2);
            $group['extra'] = round($group['extra'], 2);
            $group['discount'] = round($group['discount'], 2);
            $group['total'] = round($group['water_in_quotas'] + $group['maintenance'] + $group['extra'] - $group['discount'], 2);

            if ($search !== ''
                && stripos($group['user_name'], $search) === false
                && stripos($group['dpts'], $search) === false
                && stripos($group['ests'], $search) === false
                && stripos($group['dpos'], $search) === false) {
                continue;
            }

            $rows[] = $group;
        }

        usort($rows, fn ($a, $b) => [$a['sort_type'], $a['sort_inter']] <=> [$b['sort_type'], $b['sort_inter']]
            ?: strcasecmp($a['user_name'], $b['user_name']));

        $totals = [
            'water_consumption' => round((float) array_sum(array_column($rows, 'water_consumption')), 3),
            'water_in_quotas' => round((float) array_sum(array_column($rows, 'water_in_quotas')), 2),
            'maintenance' => round((float) array_sum(array_column($rows, 'maintenance')), 2),
            'extra' => round((float) array_sum(array_column($rows, 'extra')), 2),
            'discount' => round((float) array_sum(array_column($rows, 'discount')), 2),
            'total' => round((float) array_sum(array_column($rows, 'total')), 2),
            'pct_total' => round((float) array_sum(array_column($rows, 'pct_total')), 5),
        ];

        return [
            'year' => $year,
            'month' => $month,
            'rows' => $rows,
            'totals' => $totals,
        ];
    }

    /**
     * Ordena unidades como reportMonthlyPays: por type y luego inter_number,
     * de modo que DPT-101 aparece antes que DPT-102, y así.
     *
     * @param  array<int, array{n: string, t: int, i: int}>  $units
     * @return array<int, array{n: string, t: int, i: int}>
     */
    private function sortUnits(array $units): array
    {
        usort($units, fn ($a, $b) => [$a['t'], $a['i']] <=> [$b['t'], $b['i']]);

        return $units;
    }
}
