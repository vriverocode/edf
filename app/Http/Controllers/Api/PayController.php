<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendNotificationJob;
use App\Mail\PayClaims;
use App\Models\BankAccount;
use App\Models\Booking;
use App\Models\CreditTransaction;
use App\Models\Departament;
use App\Models\DepartmentCharge;
use App\Models\Expense;
use App\Models\FinancialAccount;
use App\Models\Multa;
use App\Models\Pay;
use App\Models\PayMethod;
use App\Models\Quota;
use App\Models\Refund;
use App\Models\Rol;
use App\Models\Sequence;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BillInvoiceService;
use App\Services\BookingExtensionCancellationService;
use App\Services\BookingPendingPayNotifier;
use App\Services\CreditService;
use App\Services\QuotaPaymentEligibilityService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Exception;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;

class PayController extends Controller
{
    private BillInvoiceService $billInvoiceService;

    private QuotaPaymentEligibilityService $quotaEligibility;

    public function __construct(
        BillInvoiceService $billInvoiceService,
        QuotaPaymentEligibilityService $quotaEligibility
    ) {
        $this->billInvoiceService = $billInvoiceService;
        $this->quotaEligibility = $quotaEligibility;
    }

    public function getPayById($id)
    {
        $pay = Pay::with([
            'booking.comunArea',
            'user',
            'quotas.departament',
            'payMethod',
            'financialTransaction.financialAccount',
            'financialTransaction.transactionCategory',
        ])->find($id);

        if (! $pay) {
            Log::warning('returnFail 404: Pago no encontrado');

            return $this->returnFail(404, ['messageType' => 'negative', 'message' => 'Pago no encontrado']);
        }

        $user = request()->user();
        if (! in_array($user->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN]) && $pay->user_id !== $user->id) {
            Log::warning('returnFail 403: No autorizado');

            return $this->returnFail(403, 'No autorizado');
        }

        if ((int) $pay->type === 1) {
            $consolidated = $pay->quotas;
            if ($consolidated->isEmpty()) {
                $quotaIds = $pay->consolidatedQuotaIds();
                $consolidated = $quotaIds !== []
                    ? Quota::query()->whereIn('id', $quotaIds)->with('departament')->get()
                    : collect([]);
            }
            $pay->setRelation('consolidated_quotas', $consolidated);

            $unitCredits = collect([]);
            if ($consolidated->isNotEmpty() && (float) ($pay->credit_applied ?? 0) > 0) {
                $creditService = new CreditService;
                $deptIds = $creditService->creditDeptIdsForQuotas($consolidated, $pay->user);

                $appliedByDept = CreditTransaction::query()
                    ->where('pay_id', $pay->id)
                    ->where('type', CreditTransaction::TYPE_APPLIED)
                    ->get()
                    ->groupBy('departament_id')
                    ->map(fn ($rows) => round((float) $rows->sum('amount'), 2));

                $allDeptIds = array_values(array_unique(array_merge(
                    $deptIds,
                    $appliedByDept->keys()->map(fn ($id) => (int) $id)->all()
                )));

                // Saldos solo de los periodos del set (multi-mes): en set
                // multi-mes antes se colaba el saldo de meses ajenos al pago.
                $balances = [];
                foreach (Quota::resolveCreditPeriods($consolidated) as $period) {
                    $partial = $creditService->getBalanceForDepartments(
                        $allDeptIds,
                        $period['month'],
                        $period['year']
                    )['detail'];

                    foreach ($partial as $deptId => $balance) {
                        $balances[$deptId] = round(($balances[$deptId] ?? 0) + (float) $balance, 2);
                    }
                }

                $deptsById = $consolidated->pluck('departament', 'departament_id')->filter();
                $missingIds = array_diff($allDeptIds, $deptsById->keys()->all());
                if ($missingIds !== []) {
                    foreach (Departament::whereIn('id', $missingIds)->get() as $missingDept) {
                        $deptsById->put($missingDept->id, $missingDept);
                    }
                }

                $unitCredits = collect($allDeptIds)->map(function ($deptId) use ($deptsById, $appliedByDept, $balances) {
                    $dept = $deptsById->get($deptId);

                    return [
                        'departament_id' => (int) $deptId,
                        'number' => $dept?->number,
                        'type' => (int) ($dept?->type ?? 1),
                        'type_label' => $dept?->type_label ?? '',
                        'applied' => round((float) ($appliedByDept[$deptId] ?? 0), 2),
                        'balance' => round((float) ($balances[$deptId] ?? 0), 2),
                    ];
                })->values();
            }
            $pay->setRelation('unit_credits', $unitCredits);
        } else {
            $pay->setRelation('consolidated_quotas', collect([]));
            $pay->setRelation('unit_credits', collect([]));
        }

        return $this->returnSuccess(200, $pay);
    }

    public function getPayQuotas($id)
    {
        $pay = Pay::with(['booking.comunArea', 'user', 'payMethod'])->find($id);

        return $this->returnSuccess(200, $pay);
    }

    public function getPaysByUser(Request $request)
    {
        $pays = Pay::with(['booking.comunArea', 'quotas.departament', 'user', 'payMethod']);

        // Filtrar por usuario si no es admin
        if (! in_array($request->user()->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN])) {
            $pays->where('user_id', $request->user()->id);
        }

        // Aplicar filtros
        $this->applyPaysFilter($pays, $request);

        if ($request->filled('paginate') && intval($request->paginate) > 0) {
            return $this->returnSuccess(200, $pays->paginate(intval($request->paginate)));
        }

        return $this->returnSuccess(200, $pays->get());
    }

    public function downloadBookingReceipt(Request $request, int $payId)
    {
        $pay = Pay::with([
            'booking.comunArea',
            'booking.departament',
            'user',
            'payMethod',
        ])->find($payId);

        if (! $pay) {
            Log::warning('returnFail 404: Pago no encontrado');

            return $this->returnFail(404, 'Pago no encontrado');
        }

        $user = request()->user();
        $isAdmin = in_array($user->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN]);
        $isOwner = $pay->user_id === $user->id;
        if (! $isAdmin && ! $isOwner) {
            Log::warning('returnFail 403: No autorizado');

            return $this->returnFail(403, 'No autorizado');
        }

        if ((int) $pay->status !== 2) {
            Log::warning('returnFail 403: El recibo solo está disponible para pagos exitosos');

            return $this->returnFail(403, 'El recibo solo está disponible para pagos exitosos');
        }

        $booking = $pay->booking;
        $pdf = Pdf::loadView('bills.booking-receipt', [
            'pay' => $pay,
            'booking' => $booking,
            'user' => $pay->user,
            'payMethod' => $pay->payMethod,
            'date' => $pay->pay_date ? Carbon::parse($pay->pay_date)->format('d/m/Y') : '—',
        ])->setPaper('letter')->setOption('isRemoteEnabled', true);

        $filename = 'recibo-reserva-'.($booking->booking_number ?? $pay->id).'.pdf';

        return $pdf->download($filename);
    }

    public function storePay(Request $request)
    {
        $validated = $this->validateFieldsFromInput($request->all());
        if (count($validated) > 0) {
            Log::warning('returnFail 400: '.$validated[0]);

            return $this->returnFail(400, $validated[0]);
        }

        if ((int) $request->type === 2) {
            $bookingExists = Booking::where('id', $request->to_pay_id)->exists();
            if (! $bookingExists) {
                Log::warning('returnFail 404: La reserva que intentas pagar no existe o ha sido eliminada.');

                return $this->returnFail(404, 'La reserva que intentas pagar no existe o ha sido eliminada.');
            }

            $hasActivePay = Pay::query()
                ->where('booking_id', $request->to_pay_id)
                ->whereIn('status', [1, 2, 6])
                ->exists();

            if ($hasActivePay) {
                Log::warning('returnFail 409: La reserva ya tiene un pago registrado');

                return $this->returnFail(409, ['messageType' => 'negative', 'message' => 'La reserva ya tiene un pago registrado']);
            }
        }

        $prefixPayId = ['s', 't', 'y', 'd'];

        $quotaIdsForPay = null;
        if ((int) $request->type === 1) {
            $syncIds = $this->setQuotaIds($request);
            $consolidatedIdsForStore = $this->normalizedConsolidatedIdsFromPayRequest($request);
            if ($consolidatedIdsForStore === null || $consolidatedIdsForStore === []) {
                $consolidatedIdsForStore = $syncIds;
            }
            $quotaIdsForPay = $consolidatedIdsForStore;

            // Un pago de cuota siempre debe traer al menos una cuota: evita
            // pagos vacios (monto 0 y sin cuotas) cuando el formulario llega
            // sin datos porque fallo la carga de la cuota.
            if (empty($quotaIdsForPay)) {
                Log::warning('returnFail 422: No hay cuotas asociadas a este pago.');

                return $this->returnFail(422, 'No hay cuotas asociadas a este pago.');
            }
        }

        if ((int) $request->type === 1 && ! empty($quotaIdsForPay)) {
            $authId = (int) $request->user()->id;
            $isAdmin = in_array($request->user()->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN]);

            // Orden de meses y cuota pagable. Se evalua antes de abrir la
            // transaccion para que un rechazo no deje nada a medias. Los admins
            // quedan exentos: registerPay.vue existe para saldar morosidad.
            if (! $isAdmin) {
                $denied = $this->quotaEligibility->check($authId, $quotaIdsForPay);

                if ($denied !== null) {
                    return $this->returnFail($denied['code'], $denied['error']);
                }

                // El monto debe cubrir la suma de las cuotas del set. Al aprobar
                // todas las cuotas pasan a pagadas, asi que un monto menor seria
                // un pago parcial no contemplado. Los admins siguen exentos:
                // registerPay permite ajustar montos al saldar morosidad.
                $quotaIdsForPaySums = Quota::whereIn('id', $quotaIdsForPay)->sum('amount');
                $creditRequested = round((float) $request->input('credit_applied', 0), 2);
                $covered = round((float) $request->amount + $creditRequested, 2);

                if ($covered + 0.01 < round((float) $quotaIdsForPaySums, 2)) {
                    Log::warning('returnFail 422: El monto no cubre la suma de las cuotas seleccionadas.');

                    return $this->returnFail(422, 'El monto no cubre la suma de las cuotas seleccionadas.');
                }
            }

            // Monto 0: solo se permite cuando el saldo a favor cubre el 100%
            // de las cuotas del set. Aplica tambien a los admins, que estan
            // exentos del chequeo de orden/monto de arriba.
            $amountRequested = round((float) $request->amount, 2);
            if ($amountRequested <= 0) {
                $creditRequestedForZero = round((float) $request->input('credit_applied', 0), 2);
                $quotaSumForZero = round((float) Quota::whereIn('id', $quotaIdsForPay)->sum('amount'), 2);

                if ($quotaSumForZero > 0 && round($amountRequested + $creditRequestedForZero, 2) + 0.01 < $quotaSumForZero) {
                    Log::warning('returnFail 422: Monto cero sin saldo a favor que cubra las cuotas.');

                    return $this->returnFail(422, 'El monto debe ser mayor a cero o contar con saldo a favor que cubra la totalidad de las cuotas.');
                }
            }

            $tenantQuotas = Quota::whereIn('id', $quotaIdsForPay)
                ->whereNotNull('peoples_x_departments_id')
                ->with(['responsiblePivot.user', 'departament'])
                ->get();

            foreach ($tenantQuotas as $tq) {
                $tenantUser = $tq->responsiblePivot?->user;
                $isTenantActive = $tenantUser && ! $tenantUser->trashed() && (int) $tenantUser->status !== 3;
                $isTenant = $isTenantActive && (int) $tq->responsiblePivot?->user_id === $authId;
                $isDepartmentOwner = (int) $tq->departament?->user_id === $authId;

                // Si el inquilino fue eliminado o ya no está activo, y quien paga es el propietario:
                // se normaliza la cuota desvinculando el inquilino para que pase a ser de la unidad
                if (! $isTenantActive && $isDepartmentOwner) {
                    $tq->update(['peoples_x_departments_id' => null]);
                    if ($tq->departament && ! $tq->departament->activeTenantPivot()) {
                        $tq->departament->update(['tenant_pays_quota' => false]);
                    }

                    continue;
                }

                if (! $isTenant && ! $isDepartmentOwner && ! $isAdmin) {
                    Log::warning('returnFail 403: Esta cuota está asignada a un inquilino. No tienes permisos para realizar el pago.');

                    return $this->returnFail(403, 'Esta cuota está asignada a un inquilino. No tienes permisos para realizar el pago.');
                }
            }
        }

        $authUser = $request->user();
        $user = $authUser;
        if ($request->has('user_id') && in_array($authUser->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN])) {
            $user = User::find((int) $request->user_id);
            if (! $user) {
                Log::warning('returnFail 404: Usuario no encontrado');

                return $this->returnFail(404, 'Usuario no encontrado');
            }
        }

        try {
            DB::beginTransaction();

            $payIdPrefix = $prefixPayId[$request->pay_method] ?? 'x';
            $bookingIdStr = (int) $request->type === 2 ? $request->to_pay_id : 'Q';

            $amount = round((float) $request->amount, 2);
            $commissionAmount = 0.0;
            if ($request->pay_method) {
                $payMethod = PayMethod::find($request->pay_method);
                if ($payMethod && $payMethod->commission_percentage > 0) {
                    $commissionAmount = round($amount * ($payMethod->commission_percentage / 100), 2);
                }
            }

            $overpaymentAmount = null;
            if ((int) $request->type === 1 && $request->has('overpayment_amount')) {
                $overpaymentAmount = round((float) $request->overpayment_amount, 2);
            }

            $pay = Pay::create([
                'user_id' => $user->id,
                'booking_id' => $request->type == 2 ? $request->to_pay_id : null,
                'quota_id' => ! empty($quotaIdsForPay) ? $quotaIdsForPay[0] : null,
                'consolidated_ids' => $quotaIdsForPay,
                'amount' => $amount,
                'commission_amount' => $commissionAmount,
                'overpayment_amount' => $overpaymentAmount,
                'reference' => $request->reference ?? '000000',
                'pay_id' => $payIdPrefix.$bookingIdStr.'-'.rand(1000, 9999),
                'pay_date' => $request->pay_date ? date('Y-m-d', strtotime($request->pay_date)) : date('Y-m-d'),
                'type' => $request->type,
                'pay_method' => $request->pay_method,
                'status' => 1,
            ]);

            if ($request->type == 1 && ! empty($quotaIdsForPay)) {
                $pay->quotas()->sync($quotaIdsForPay);
            }

            // Crédito (saldo a favor): se aplica sobre cualquier periodo del
            // set seleccionado (multi-mes); se consume al aprobar, y cada
            // saldo solo descuenta cuotas de su propio mes/año.
            if ((int) $request->type === 1 && ! empty($quotaIdsForPay)) {
                $creditRequested = round((float) $request->input('credit_applied', 0), 2);
                if ($creditRequested > 0) {
                    $quotasForCredit = Quota::whereIn('id', $quotaIdsForPay)->get();

                    if (Quota::resolveCreditPeriods($quotasForCredit) === []) {
                        DB::rollBack();

                        Log::warning('returnFail 422: El saldo a favor requiere al menos una cuota mensual en el pago.');

                        return $this->returnFail(422, 'El saldo a favor solo aplica cuando las cuotas del pago tienen un periodo definido.');
                    }

                    $creditService = new CreditService;
                    $available = $creditService->maxApplicableForQuotas($quotasForCredit, $user);

                    if ($creditRequested > round($available, 2) + 0.009) {
                        DB::rollBack();

                        Log::warning('returnFail 422: El saldo a favor disponible no es suficiente para este pago.');

                        return $this->returnFail(422, 'El saldo a favor disponible no es suficiente para este pago.');
                    }

                    $pay->update(['credit_applied' => $creditRequested]);
                }
            }

            // El voucher se guarda dentro de la transacción: si la subida
            // falla se revierte todo y el pago nunca queda registrado sin
            // comprobante. Los pagos online (pay_method 3) no usan voucher.
            if ((int) $request->pay_method !== 3) {
                try {
                    $this->uploadVaucher($request, $pay);
                } catch (\Throwable $e) {
                    DB::rollBack();
                    Log::error('Error al subir voucher en storePay: '.$e->getMessage(), ['exception' => $e]);

                    return $this->returnFail(422, $e->getMessage() ?: 'Voucher es requerido');
                }
            }

            $this->afterPayAction($pay);

            DB::commit();
        } catch (Exception $e) {
            DB::rollBack();
            Log::error('Error en storePay: '.$e->getMessage(), ['exception' => $e]);

            return $this->returnFail(500, 'Ocurrió un error al procesar el pago. Intente nuevamente.');
        }

        try {
            $this->sendNotification($pay);
        } catch (\Throwable $e) {
            Log::error('Error en notificación storePay: '.$e->getMessage());
        }

        return $this->returnSuccess(200, ['idPay' => $pay->id]);
    }

    public function updateStatus(Request $request, $payId)
    {
        $pay = Pay::with(['booking', 'payMethod', 'quotas'])->find($payId);

        if (! $payId) {
            Log::warning('returnFail 404: Pago no encontrado');

            return $this->returnFail(404, ['messageType' => 'negative', 'message' => 'Pago no encontrado']);
        }

        try {
            $pay->update([
                'status' => $request->status,
            ]);
            $this->payStatusActionByType($pay);
        } catch (Exception $th) {
            Log::error('Error al cambiar estado del pago '.$payId.': '.$th->getMessage(), ['exception' => $th]);

            return $this->returnFail(500, ['messageType' => 'negative', 'message' => 'Error al cambiar estado de pago']);
        }

        return $this->returnSuccess(200, [
            'status' => $pay->status,
        ]);
    }

    public function validatePayment(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'status' => ['required', 'integer', 'in:2,3'],
            'financial_account_id' => ['required_if:status,2', 'nullable', 'exists:financial_accounts,id'],
            'transaction_category_id' => ['required_if:status,2', 'nullable', 'exists:transaction_categories,id'],
            'actual_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        if ($validator->fails()) {
            Log::warning('returnFail 422: '.$validator->errors()->first());

            return $this->returnFail(422, ['messageType' => 'negative', 'message' => $validator->errors()->first()]);
        }

        $statusAction = (int) $request->status;

        DB::beginTransaction();
        try {
            $pay = Pay::query()->with(['booking', 'quotas'])->lockForUpdate()->find($id);

            if (! $pay) {
                DB::rollBack();

                Log::warning('returnFail 404: Pago no encontrado');

                return $this->returnFail(404, ['messageType' => 'negative', 'message' => 'Pago no encontrado']);
            }

            if ((int) $pay->status !== 1) {
                DB::rollBack();

                Log::warning('returnFail 409: Este pago ya fue validado.');

                return $this->returnFail(409, ['messageType' => 'negative', 'message' => 'Este pago ya fue validado.']);
            }

            if ($statusAction === 3) {
                $pay->update(['status' => 3]);

                if ((int) $pay->type === 2 && $pay->booking_id) {
                    $this->cancelBooking($pay->booking_id);
                }

                if ((int) $pay->type === 1) {
                    $this->releaseQuotasOnRejection($pay);
                }

                DB::commit();

                if ((int) $pay->type === 2) {
                    $pay->refresh();
                    $this->sendReserveNotification($pay);
                }

                return $this->returnSuccess(200, [
                    'pay' => $pay,
                    'transaction' => null,
                ]);
            }

            /** Aprobación (status 2) — contabilización */
            if (Transaction::query()->where('pay_id', $pay->id)->exists()) {
                DB::rollBack();

                Log::warning('returnFail 409: Ya existe una transacción contable asociada a este pago.');

                return $this->returnFail(409, ['messageType' => 'negative', 'message' => 'Ya existe una transacción contable asociada a este pago.']);
            }

            $pay->update(['status' => 2]);

            if ((int) $pay->type === 1) {
                $quotaIds = $pay->consolidatedQuotaIds();
                if ($quotaIds === []) {
                    DB::rollBack();

                    Log::warning('returnFail 422: No hay cuotas asociadas a este pago.');

                    return $this->returnFail(422, [
                        'messageType' => 'negative',
                        'message' => 'No hay cuotas asociadas a este pago.',
                    ]);
                }

                $lockedQuotas = Quota::query()
                    ->whereIn('id', $quotaIds)
                    ->lockForUpdate()
                    ->pluck('id')
                    ->all();

                sort($quotaIds);
                sort($lockedQuotas);
                if ($lockedQuotas !== $quotaIds) {
                    DB::rollBack();

                    Log::warning('returnFail 422: Una o más cuotas del pago consolidado no existen.');

                    return $this->returnFail(422, ['messageType' => 'negative', 'message' => 'Una o más cuotas del pago consolidado no existen.']);
                }

                $creditService = new CreditService;
                $creditRequested = round((float) ($pay->credit_applied ?? 0), 2);

                if ($creditRequested > 0) {
                    $quotasForCredit = Quota::whereIn('id', $quotaIds)->get();

                    if (Quota::resolveCreditPeriods($quotasForCredit) === []) {
                        DB::rollBack();

                        Log::warning('returnFail 422: El saldo a favor requiere al menos una cuota mensual en el pago.');

                        return $this->returnFail(422, [
                            'messageType' => 'negative',
                            'message' => 'El saldo a favor solo aplica cuando las cuotas del pago tienen un periodo definido.',
                        ]);
                    }

                    // Multi-mes: cada saldo se consume contra las cuotas de su
                    // propio periodo (tope por depto y periodo), derivado del
                    // set, determinístico entre el alta y la aprobación.
                    $creditConsumed = $creditService->applyCreditToConsolidated(
                        $quotasForCredit,
                        $creditRequested,
                        $pay
                    );

                    if (round($creditConsumed, 2) < $creditRequested) {
                        DB::rollBack();

                        Log::warning('returnFail 422: El saldo a favor disponible no es suficiente para aprobar este pago.');

                        return $this->returnFail(422, [
                            'messageType' => 'negative',
                            'message' => 'El saldo a favor disponible no es suficiente para aprobar este pago.',
                        ]);
                    }

                    $pay->update(['credit_applied' => $creditConsumed]);
                }

                /** En este sistema el estado pagado efectivo es 3 ("Exitoso") */
                Quota::query()->whereIn('id', $quotaIds)->update(['status' => 3]);

                $this->incrementChargeInstallments($quotaIds);

                $shouldSendInvoice = true;

                // Detectar sobrepago y crear crédito
                $actualAmount = $request->has('actual_amount') ? round((float) $request->actual_amount, 2) : null;
                $payAmount = round((float) $pay->amount, 2);

                $requestOverpayment = $actualAmount !== null && $actualAmount > $payAmount
                    ? round($actualAmount - $payAmount, 2)
                    : 0.0;
                $storedOverpayment = $requestOverpayment === 0.0
                    && $pay->overpayment_amount
                    && (float) $pay->overpayment_amount > $payAmount
                    ? round((float) $pay->overpayment_amount - $payAmount, 2)
                    : 0.0;
                $creditToCreate = max($requestOverpayment, $storedOverpayment);

                $creditMonth = null;
                $creditYear = null;
                if ($creditToCreate > 0) {
                    // El admin debe indicar el mes/año al que aplica el saldo.
                    $creditMonth = $request->input('credit_applicable_month');
                    $creditYear = $request->input('credit_applicable_year');
                    $creditMonth = is_numeric($creditMonth) ? (int) $creditMonth : null;
                    $creditYear = is_numeric($creditYear) ? (int) $creditYear : null;

                    if ($creditMonth === null || $creditMonth < 1 || $creditMonth > 12 || $creditYear === null) {
                        DB::rollBack();

                        Log::warning('returnFail 422: El saldo por sobrepago requiere mes y año de aplicación.');

                        return $this->returnFail(422, [
                            'messageType' => 'negative',
                            'message' => 'Selecciona el mes y año de aplicación del saldo a favor.',
                        ]);
                    }
                }

                if ($requestOverpayment > 0) {
                    $creditAmount = $requestOverpayment;
                    $firstQuota = Quota::with('departament')->find($quotaIds[0]);
                    if ($firstQuota && $creditAmount > 0) {
                        $creditService->createCredit($firstQuota->departament, $creditAmount, $pay, $creditMonth, $creditYear);
                        $pay->update(['overpayment_amount' => $actualAmount]);
                    }
                } elseif ($storedOverpayment > 0) {
                    $creditAmount = $storedOverpayment;
                    $firstQuota = Quota::with('departament')->find($quotaIds[0]);
                    if ($firstQuota && $creditAmount > 0) {
                        $creditService->createCredit($firstQuota->departament, $creditAmount, $pay, $creditMonth, $creditYear);
                    }
                }
            } elseif ((int) $pay->type === 2 && $pay->booking_id) {
                $this->approveBooking($pay);
            }

            $financialAccountId = (int) $request->financial_account_id;
            $financialAccount = FinancialAccount::query()
                ->whereKey($financialAccountId)
                ->lockForUpdate()
                ->first();

            if (! $financialAccount || (int) $financialAccount->status !== 1) {
                DB::rollBack();

                Log::warning('returnFail 422: Cuenta financiera inválida o inactiva.');

                return $this->returnFail(422, ['messageType' => 'negative', 'message' => 'Cuenta financiera inválida o inactiva.']);
            }

            $amount = round((float) $pay->net_amount, 2);
            $financialAccount->current_balance = round((float) $financialAccount->current_balance + $amount, 2);
            $financialAccount->save();

            $transaction = Transaction::create([
                'financial_account_id' => $financialAccount->id,
                'transaction_category_id' => (int) $request->transaction_category_id,
                'pay_id' => $pay->id,
                'amount' => $amount,
                'date' => now()->toDateString(),
                'reference' => (string) $pay->reference,
                'description' => sprintf('Ingreso validación de pago #%s', $pay->pay_id ?? $pay->id),
                'status' => 1,
                'type' => 1,
            ]);

            DB::commit();

            $pay->refresh()->loadMissing(['financialTransaction', 'payMethod']);

            if ((int) $pay->type === 1 && isset($shouldSendInvoice) && $shouldSendInvoice) {
                $this->billInvoiceService->sendBillInvoicesForPay($pay);
            }

            if ((int) $pay->type === 2) {
                $this->sendReserveNotification($pay);
            }

            return $this->returnSuccess(200, [
                'pay' => $pay,
                'transaction' => $transaction,
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error($e);

            return $this->returnFail(500, ['messageType' => 'negative', 'message' => $e->getMessage()]);
        }
    }

    public function refund(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'booking_id' => ['required', 'integer', 'exists:bookings,id'],
            'pay_id' => ['required', 'integer', 'exists:pays,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['nullable', 'string', 'max:500'],
            'vaucher' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'bank_account_id' => ['required', 'integer'],
        ]);

        if ($validator->fails()) {
            Log::warning('returnFail 422: '.$validator->errors()->first());

            return $this->returnFail(422, $validator->errors()->first());
        }

        DB::beginTransaction();
        try {
            $pay = Pay::with('booking.comunArea')->lockForUpdate()->find($request->pay_id);

            if (! $pay || ! in_array((int) $pay->status, [2, 4, 6])) {
                DB::rollBack();

                Log::warning('returnFail 409: El pago no está en estado aprobado, reembolsado parcialmente o pendiente por devolución.');

                return $this->returnFail(409, 'El pago no está en estado aprobado, reembolsado parcialmente o pendiente por devolución.');
            }

            $booking = $pay->booking;

            if (! $booking) {
                DB::rollBack();

                Log::warning('returnFail 409: El pago no tiene una reserva asociada.');

                return $this->returnFail(409, 'El pago no tiene una reserva asociada.');
            }

            $hasBankAccount = BankAccount::where('user_id', $booking->user_id)
                ->where('status', true)
                ->exists();

            if (! $hasBankAccount) {
                DB::rollBack();

                $this->notifyMissingBankAccount($booking);

                Log::warning('returnFail 409: El usuario no tiene cuenta bancaria registrada. Se le notificó para que registre una.');

                return $this->returnFail(409, 'El usuario no tiene cuenta bancaria registrada. Se le notificó para que registre una.');
            }

            $bankAccount = BankAccount::find($request->bank_account_id);
            if (! $bankAccount || (int) $bankAccount->user_id !== (int) $booking->user_id) {
                DB::rollBack();

                Log::warning('returnFail 403: La cuenta bancaria no pertenece al usuario de la reserva.');

                return $this->returnFail(403, 'La cuenta bancaria no pertenece al usuario de la reserva.');
            }

            $isWarranty = $booking->kind === 'warranty';
            $kind = $isWarranty ? 'warranty' : 'cancellation';

            // El reembolso es siempre TOTAL: se devuelve el saldo restante del pago.
            $alreadyRefunded = round((float) $pay->refunds()->sum('amount'), 2);
            $amount = round((float) $pay->amount - $alreadyRefunded, 2);

            if ($amount <= 0) {
                DB::rollBack();

                Log::warning('returnFail 409: Este pago ya fue reembolsado en su totalidad.');

                return $this->returnFail(409, 'Este pago ya fue reembolsado en su totalidad.');
            }

            $reason = $request->reason ?? ($isWarranty
                ? 'Devolución de garantía por reserva completada'
                : 'Devolución por cancelación de reserva');

            $vaucherPath = $this->uploadRefundVaucher($request);

            Refund::create([
                'booking_id' => $request->booking_id,
                'pay_id' => $request->pay_id,
                'amount' => $amount,
                'reason' => $reason,
                'type' => 'booking',
                'kind' => $kind,
                'vaucher' => $vaucherPath,
                'bank_account_id' => $bankAccount->id,
                'bank_account_snapshot' => [
                    'name' => $bankAccount->name,
                    'data' => $bankAccount->data,
                ],
                'status' => 'completed',
            ]);

            // Reembolso total → pago siempre queda como "Reembolsado"
            $pay->update(['status' => 5]);

            // La reserva queda completada tras la devolución
            $booking->update(['status' => Booking::STATUS_COMPLETED]);

            DB::commit();

            SendNotificationJob::dispatch($pay->user_id, 'Devolución procesada', 'Se procesó la devolución de S/ '.number_format($amount, 2).' por la reserva #'.($booking->booking_number ?? ''), '/client/reserves/view/'.$booking->id, ['booking_id' => $booking->id, 'icon' => 'eva-undo-outline']);

            return $this->returnSuccess(200, ['message' => 'Devolución registrada correctamente.']);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error($e);

            return $this->returnFail(500, 'Error al procesar la devolución: '.$e->getMessage());
        }
    }

    public function getRefunds(Request $request)
    {
        $perPage = $request->filled('paginate') && intval($request->paginate) > 0
            ? intval($request->paginate)
            : 20;

        $status = $request->input('status');
        $month = $request->filled('month') ? (int) $request->input('month') : null;
        $year = $request->filled('year') ? (int) $request->input('year') : now()->year;
        $userTerm = $request->filled('user') ? '%'.$request->input('user').'%' : null;
        $deptTerm = $request->filled('departament') ? '%'.$request->input('departament').'%' : null;

        $completed = $this->refundListQuery($userTerm, $deptTerm, $month, $year);
        $pending = $this->pendingRefundListQuery($userTerm, $deptTerm, $month, $year);

        $query = match ($status) {
            'pending' => $pending,
            'completed' => $completed,
            default => $completed->unionAll($pending),
        };

        $paginator = $query
            ->orderByRaw("CASE WHEN row_status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $rows = $paginator->getCollection();
        $completedModels = Refund::with(['booking.user', 'booking.departament', 'booking.comunArea', 'pay'])
            ->whereIn('id', $rows->where('row_status', 'completed')->pluck('id'))
            ->get()
            ->keyBy('id');
        $pendingModels = Pay::with(['booking.user', 'booking.departament', 'booking.comunArea'])
            ->whereIn('id', $rows->where('row_status', 'pending')->pluck('id'))
            ->get()
            ->keyBy('id');

        $paginator->setCollection(
            $rows->map(fn ($row) => $row->row_status === 'pending'
                ? $this->formatPendingRefund($pendingModels->get($row->id))
                : $this->formatCompletedRefund($completedModels->get($row->id))
            )->filter()->values()
        );

        return $this->returnSuccess(200, $paginator);
    }

    public function getRefundById($id)
    {
        $refund = Refund::with([
            'booking.user',
            'booking.departament',
            'booking.comunArea',
            'bankAccount',
        ])->find($id);

        if (! $refund) {
            Log::warning('returnFail 404: Devolución no encontrada');

            return $this->returnFail(404, ['messageType' => 'negative', 'message' => 'Devolución no encontrada']);
        }

        return $this->returnSuccess(200, $refund);
    }

    private function refundListQuery(?string $userTerm, ?string $deptTerm, ?int $month, int $year): Builder
    {
        return DB::table('table_refunds as r')
            ->leftJoin('bookings as rb', 'rb.id', '=', 'r.booking_id')
            ->leftJoin('users as ru', 'ru.id', '=', 'rb.user_id')
            ->leftJoin('departaments as rd', 'rd.id', '=', 'rb.departament_id')
            ->whereNull('r.deleted_at')
            ->when($userTerm, fn ($query) => $query->where(fn ($q) => $q
                ->where('ru.name', 'like', $userTerm)
                ->orWhere('ru.email', 'like', $userTerm)))
            ->when($deptTerm, fn ($query) => $query->where('rd.number', 'like', $deptTerm))
            ->when($month, fn ($query) => $query
                ->whereMonth('r.created_at', $month)
                ->whereYear('r.created_at', $year))
            ->select([
                'r.id as id',
                'r.created_at as created_at',
                'r.booking_id as booking_id',
                'r.pay_id as pay_id',
                DB::raw("'completed' as row_status"),
            ]);
    }

    private function pendingRefundListQuery(?string $userTerm, ?string $deptTerm, ?int $month, int $year): Builder
    {
        // Pagos marcados como "Pendiente por devolución" (status 6) que todavia
        // no tienen fila en table_refunds: se listan como devoluciones pendientes.
        return DB::table('pays as p')
            ->leftJoin('bookings as pb', 'pb.id', '=', 'p.booking_id')
            ->leftJoin('users as pu', 'pu.id', '=', 'pb.user_id')
            ->leftJoin('departaments as pd', 'pd.id', '=', 'pb.departament_id')
            ->whereNull('p.deleted_at')
            ->where('p.status', 6)
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))
                ->from('table_refunds')
                ->whereColumn('table_refunds.pay_id', 'p.id')
                ->whereNull('table_refunds.deleted_at'))
            ->when($userTerm, fn ($query) => $query->where(fn ($q) => $q
                ->where('pu.name', 'like', $userTerm)
                ->orWhere('pu.email', 'like', $userTerm)))
            ->when($deptTerm, fn ($query) => $query->where('pd.number', 'like', $deptTerm))
            ->when($month, fn ($query) => $query
                ->whereMonth('p.created_at', $month)
                ->whereYear('p.created_at', $year))
            ->select([
                'p.id as id',
                'p.created_at as created_at',
                'p.booking_id as booking_id',
                'p.id as pay_id',
                DB::raw("'pending' as row_status"),
            ]);
    }

    private function formatCompletedRefund(?Refund $refund): ?array
    {
        if (! $refund) {
            return null;
        }

        $booking = $refund->booking;

        return [
            'row_key' => 'refund-'.$refund->id,
            'source' => 'refund',
            'id' => $refund->id,
            'created_at' => $refund->created_at,
            'booking_id' => $refund->booking_id,
            'booking_number' => $booking?->booking_number ?? '—',
            'user_name' => $booking?->user?->name ?? '—',
            'departament_number' => $booking?->departament?->number ?? '—',
            'comun_area' => $booking?->comunArea?->name ?? '—',
            'amount' => round((float) $refund->amount, 2),
            'kind' => $refund->kind,
            'kind_label' => $this->refundKindLabel($refund->kind),
            'reason' => $refund->reason,
            'vaucher' => $refund->vaucher,
            'bank_name' => $refund->bank_account_snapshot['name'] ?? '—',
            'status' => $refund->status,
            'row_status' => 'completed',
            'status_label' => 'Completada',
            'status_color' => 'positive',
            'pay_id' => $refund->pay_id,
            'pay_status' => $refund->pay?->status,
            'pay_status_label' => $refund->pay?->status_label,
        ];
    }

    private function formatPendingRefund(?Pay $pay): ?array
    {
        if (! $pay) {
            return null;
        }

        $booking = $pay->booking;

        return [
            'row_key' => 'pending-'.$pay->id,
            'source' => 'pending',
            'id' => $pay->id,
            'created_at' => $pay->created_at,
            'booking_id' => $pay->booking_id,
            'booking_number' => $booking?->booking_number ?? '—',
            'user_name' => $booking?->user?->name ?? '—',
            'departament_number' => $booking?->departament?->number ?? '—',
            'comun_area' => $booking?->comunArea?->name ?? '—',
            'amount' => round((float) $pay->amount, 2),
            'kind' => $booking?->kind,
            'kind_label' => $this->refundKindLabel($booking?->kind),
            'reason' => null,
            'vaucher' => null,
            'bank_name' => '—',
            'status' => null,
            'row_status' => 'pending',
            'status_label' => 'Pendiente',
            'status_color' => 'warning',
            'pay_id' => $pay->id,
            'pay_status' => $pay->status,
            'pay_status_label' => $pay->status_label,
        ];
    }

    private function refundKindLabel(?string $kind): string
    {
        return match ($kind) {
            'warranty' => 'Garantía',
            'cancellation' => 'Cancelación',
            default => '—',
        };
    }

    public function getClaimSequence(Request $request)
    {
        $sequence = Sequence::where('name', 'claims')->first();

        return $this->returnSuccess(200, $sequence->value);
    }

    public function notifyMissingBankAccountRequest(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'booking_id' => ['required', 'integer', 'exists:bookings,id'],
        ]);

        if ($validator->fails()) {
            Log::warning('returnFail 422: '.$validator->errors()->first());

            return $this->returnFail(422, $validator->errors()->first());
        }

        $booking = Booking::find($request->booking_id);
        $this->notifyMissingBankAccount($booking);

        return $this->returnSuccess(200, 'Notificación enviada al usuario.');
    }

    private function normalizedConsolidatedIdsFromPayRequest(Request $request): ?array
    {
        $raw = $request->input('consolidated_ids');

        if ($raw === null || $raw === '' || $raw === []) {
            return null;
        }

        if (is_array($raw)) {
            return array_values(array_unique(array_filter(array_map('intval', $raw))));
        }

        if (is_string($raw)) {
            $decoded = json_decode($raw, true);

            return is_array($decoded)
                ? array_values(array_unique(array_filter(array_map('intval', $decoded))))
                : null;
        }

        return null;
    }

    public function processCulqiPayment(Request $request)
    {
        $rules = [
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'amount' => ['required', 'numeric'],
            // Campos de la reserva (según tu BookingController)
            'comun_area_id' => ['required', 'exists:comun_areas,id'],
            'date' => ['required', 'date'],
            'time_from' => ['required'],
            'time_to' => ['required'],
            'type' => ['required', 'numeric'], // 1: Cuota, 2: Reserva
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            Log::warning('returnFail 400: '.$validator->errors()->first());

            return $this->returnFail(400, $validator->errors()->first());
        }

        try {
            // 2. Intentar el cobro en Culqi primero
            $response = Http::withToken(env('CULQI_SECRET_KEY'), 'Bearer')
                ->post('https://api.culqi.com/v2/charges', [
                    'amount' => (int) ($request->amount * 100),
                    'currency_code' => 'PEN',
                    'email' => $request->email,
                    'source_id' => $request->token,
                    'description' => 'Pago y creación de reserva automática',
                ]);

            $culqiData = $response->json();

            if ($response->successful()) {
                // 3. El pago es válido, ahora creamos los registros en la BD
                return DB::transaction(function () use ($request, $culqiData) {

                    // Creamos el registro del Pago (Pay)
                    $pay = Pay::create([
                        'user_id' => $request->user()->id,
                        'amount' => $request->amount,
                        'reference' => $culqiData['id'], // ID de transacción de Culqi
                        'pay_id' => 'CULQI-'.$request->comun_area_id.'-'.rand(100, 999),
                        'pay_date' => date('Y-m-d'),
                        'type' => 2, // Tipo Pago de Reserva
                        'pay_method' => 3, // Online
                        'status' => 1,  // Aprobado
                    ]);

                    // Ejecutamos tus acciones post-pago y notificaciones
                    $this->afterPayAction($pay);

                    // El pago online no adjunta voucher; solo se sube si el
                    // cliente envió un archivo.
                    if ($request->hasFile('vaucher')) {
                        $this->uploadVaucher($request, $pay);
                    }

                    $this->sendNotification($pay);

                    return $this->returnSuccess(200, [
                        'idPay' => $pay->id,
                    ]);
                });
            }

            Log::warning('returnFail 400: '.($culqiData['user_message'] ?? 'Pago rechazado'));

            return $this->returnFail(400, $culqiData['user_message'] ?? 'Pago rechazado');
        } catch (Exception $e) {
            Log::error('Error procesando pago Culqi: '.$e->getMessage(), ['exception' => $e, 'user_id' => $request->user()?->id]);

            return $this->returnFail(500, 'Error procesando la operación');
        }
    }

    public function claimsByPay(Request $request)
    {
        // $vaucherPath = $this->uploadVaucher($request, $request, 2);
        try {
            $rawSequence = intval($request->sequence);
            $formattedSequence = '0'.str_pad($rawSequence, 5, '0', STR_PAD_LEFT);
            $claimData = [
                'sequence' => $formattedSequence,
                'fullname' => $request->fullname,
                'doctype' => $request->doctype,
                'document' => $request->document,
                'floor' => $request->floor,
                'departament' => $request->department,
                'phone' => $request->phone,
                'email' => $request->email,
                'service_type' => $request->service_type,
                'service_number' => $request->service_number,
                'service_date' => $request->claim_date,
                'amount' => $request->amount,
                'claim_type' => $request->claim_type,
                'claim_date' => Carbon::parse($request->claim_date)->format('d/m/Y'),
                'claim_description' => $request->claim_description,
                'claim_vaucher' => $vaucherPath ?? '',
                'createDate' => Carbon::parse($request->create_date)->format('d/m/Y'),
            ];
            Mail::to($request->user()->email)->send(new PayClaims($claimData));
            Mail::to('test@edificiopacifik.com')->send(new PayClaims($claimData));

            Sequence::where('name', 'claims')->update([
                'value' => $rawSequence + 1,
            ]);
        } catch (Exception $th) {
            Log::error('Error en claimsByPay: '.$th->getMessage(), ['exception' => $th]);

            return $this->returnFail(500, $th->getMessage());
        }

        return $this->returnSuccess(200, $claimData);
    }

    private function afterPayAction($pay)
    {
        if ($pay->type == 2) {
            $this->updateBooking($pay->booking_id, $pay->user_id);
        }

        $this->updateQuota($pay->quotas);
        /** Cuotas de mantenimiento: el estado efectivo ("Exitoso") se aplica solo al aprobar vía validatePayment */
    }

    private function payStatusActionByType(Pay $pay)
    {
        if ($pay->type == 2) {
            $this->bookingActionByStatus($pay);
        } elseif ($pay->type == 1) {
            $this->quotaActionByStatus($pay);
        }
    }

    /**
     * Al rechazar un pago de cuotas, devuelve las cuotas a "Pago pendiente" (1)
     * para que el cliente pueda volver a pagar. Solo toca las cuotas que este
     * pago dejó en "Pendiente de aprob." (2); nunca pisa cuotas ya pagadas (3).
     */
    private function releaseQuotasOnRejection(Pay $pay): void
    {
        $quotaIds = $pay->consolidatedQuotaIds();
        if ($quotaIds === []) {
            return;
        }

        Quota::query()
            ->whereIn('id', $quotaIds)
            ->where('status', 2)
            ->update(['status' => 1]);
    }

    private function quotaActionByStatus($pay)
    {
        $payStatus = (int) $pay->status;
        $newStatus = in_array($payStatus, [0, 3], true) ? 1 : 3;
        foreach ($pay->quotas as $quota) {
            $quota->update(['status' => $newStatus]);
        }

        // Enviar recibos por correo solo cuando se aprueba el pago (status 2)
        if ($payStatus === 2) {
            $this->billInvoiceService->sendBillInvoicesForPay($pay);
        }
    }

    private function bookingActionByStatus($pay)
    {
        $returnMessage = $pay->status == 0
            ? ['messageType' => 'negative', 'message' => 'Pago cancelado con exito']
            : ['messageType' => 'positive', 'message' => 'Pago aprobado con exito'];

        $pay->status == 0
            ? $this->cancelBooking($pay->booking_id)
            : $this->approveBooking($pay);

        $this->sendReserveNotification($pay);

        return $returnMessage;
    }

    private function cancelBooking($booking)
    {
        $CANCEL_VALUE = 0;
        $booking = Booking::find($booking);
        $booking->update([
            'status' => $CANCEL_VALUE,
        ]);

        BookingExtensionCancellationService::cancelExtensionsFor(
            $booking,
            'Cancelada por rechazo de pago de la reserva original #'.$booking->booking_number
        );
    }

    private function approveBooking($pay)
    {
        $booking = Booking::find($pay->booking_id);
        // Al aprobar el pago la reserva pasa a Exitosa (también las extensiones type 4);
        // el cron app:auto-complete-bookings las completará al finalizar el horario (sin reembolso).
        $booking->update([
            'status' => Booking::STATUS_SUCCESS,
            'pay_id' => $pay->id,
        ]);
    }

    private function validateFieldsFromInput($inputs)
    {

        $rules = $inputs['pay_method'] != 3
            ? [
                'amount' => ['required', 'numeric'],
                'pay_date' => ['required', 'date', 'before_or_equal:today'],
                'reference' => ['required', 'regex:/^[0-9 &]+$/i'],
                'pay_method' => ['required', 'numeric'],
                'vaucher' => ['required', 'file'],

            ]
            : [
                'amount' => ['required', 'numeric'],
                'pay_method' => ['required', 'numeric'],
            ];

        $messages = [
            'amount.required' => 'El monto es requerido',
            'amount.numeric' => 'El monto no es valido',
            'pay_date.required' => 'La fecha es requerida',
            'pay_date.date' => 'La fecha no es valida',
            'pay_date.before_or_equal' => 'La fecha de pago no puede ser mayor a la fecha actual',
            'reference.required' => 'la referencia es requerida',
            'reference.regex' => 'la referencia no es valida',
            'pay_method.required' => 'Metodo de pago es requerido',
            'pay_method.numeric' => 'Metodo de pago no es valido',
            'vaucher.required' => 'Voucher es requerido',
            'vaucher.file' => 'Voucher no valido',

        ];

        $validator = Validator::make($inputs, $rules, $messages)->errors();

        return $validator->all();
    }

    public function uploadVoucher(Request $request, $id)
    {
        $pay = Pay::find($id);
        if (! $pay) {
            Log::warning('returnFail 404: Pago no encontrado');

            return $this->returnFail(404, 'Pago no encontrado');
        }

        try {
            $this->uploadVaucher($request, $pay);
        } catch (Exception $e) {
            Log::error('Error al subir voucher (pay '.$id.'): '.$e->getMessage(), ['exception' => $e, 'pay_id' => $pay->id, 'user_id' => $request->user()?->id]);

            return $this->returnFail(422, $e->getMessage());
        }

        return $this->returnSuccess(200, $pay);
    }

    private function uploadVaucher(Request $request, Pay $pay, int $type = 1): string
    {
        if ($type == 1 && $pay->vaucher) {
            return $pay->vaucher;
        }

        // Nunca se guarda un pago con voucher nulo: si el archivo no llega se
        // aborta la operación para que el llamador revierta el registro.
        if (! $request->hasFile('vaucher')) {
            throw new Exception('Voucher es requerido');
        }

        $validator = Validator::make($request->all(), [
            'vaucher' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:15360'],
        ], [
            'vaucher.required' => 'Voucher es requerido',
            'vaucher.file' => 'Voucher no valido',
            'vaucher.image' => 'Voucher no valido',
            'vaucher.mimes' => 'El voucher debe ser una imagen jpg, jpeg, png o webp',
            'vaucher.max' => 'El voucher no debe superar los 15 MB',
        ]);

        if ($validator->fails()) {
            throw new Exception($validator->errors()->first());
        }

        $rand = rand(1000000, 9999999);
        $id = $type == 1 ? $pay->id : $pay->sequence;
        $folder = $type == 1 ? 'vaucher' : 'claims';
        $fileName = trim(str_replace(' ', '_', (string) $id)) ?: 'voucher';
        $originalName = $request->file('vaucher')->getClientOriginalName();
        $extension = pathinfo($originalName, PATHINFO_EXTENSION) ?: $request->file('vaucher')->extension();
        $storedName = "{$rand}_{$fileName}.{$extension}";
        $directory = public_path()."/images/{$folder}/";

        if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new Exception('No se pudo guardar el voucher');
        }

        if (! $request->file('vaucher')->move($directory, $storedName)) {
            throw new Exception('No se pudo guardar el voucher');
        }

        $path = "/public/images/{$folder}/{$storedName}";

        if ($path === '' || $path === "/public/images/{$folder}/") {
            throw new Exception('No se pudo guardar el voucher');
        }

        if ($type == 1) {
            $pay->vaucher = $path;
            $pay->save();
        }

        return $path;
    }

    private function uploadRefundVaucher(Request $request): string
    {
        $rand = rand(1000000, 9999999);
        $fileName = trim(str_replace(' ', '_', $request->booking_id));
        $originalName = $request->file('vaucher')->getClientOriginalName();
        $extension = pathinfo($originalName, PATHINFO_EXTENSION) ?: $request->file('vaucher')->extension();
        $path = "/public/images/refunds/{$rand}_{$fileName}.{$extension}";
        $folder = public_path().'/images/refunds/';

        if (! is_dir($folder)) {
            mkdir($folder, 0755, true);
        }

        $request->file('vaucher')->move($folder, basename($path));

        return $path;
    }

    private function notifyMissingBankAccount($booking): void
    {
        SendNotificationJob::dispatch($booking->user_id, 'Registra tu cuenta bancaria', 'Para recibir la devolución de tu reserva #'.$booking->booking_number.', registra tu cuenta bancaria o Yape.', '/client/account-bank', ['booking_id' => $booking->id, 'icon' => 'eva-credit-card-outline']);
    }

    private function updateBooking($id, $user)
    {
        $booking = Booking::find($id);
        if (! $booking) {
            return;
        }
        $booking->update(['status' => 2]);
        $this->successReserveNotification($id, $booking);
    }

    private function updateQuota($quotas)
    {
        $VALIDATION_PENDING_STATUS = 2;
        foreach ($quotas as $quota) {
            Quota::find($quota->id)->update([
                'status' => $VALIDATION_PENDING_STATUS,
            ]);
        }
    }

    private function setQuotaIds(Request $request): array
    {
        $raw = $request->has('quota_ids') ? $request->quota_ids : [$request->to_pay_id];

        return array_values(array_unique(array_filter(array_map('intval', (array) $raw))));
    }

    private function sendNotification($pay)
    {
        $dataNotificaction = $this->getDataToNotification($pay);

        SendNotificationJob::dispatch($pay->user_id, $dataNotificaction[0]['title'], $dataNotificaction[0]['message'], $dataNotificaction[0]['url'], $dataNotificaction[0]['meta']);
        SendNotificationJob::dispatch(1, $dataNotificaction[1]['title'], $dataNotificaction[1]['message'], $dataNotificaction[1]['url'], $dataNotificaction[1]['meta']);
    }

    private function getDataToNotification($pay)
    {
        $bookingNumber = $pay->booking?->booking_number ?? '#'.$pay->id;
        // Pago consolidado multi-mes: listar cada periodo distinto en vez de
        // mostrar solo el mes de la primera cuota.
        $periodLabels = $pay->quotas
            ->map(fn ($quota) => $quota->month_label)
            ->filter()
            ->unique()
            ->values();
        $monthLabel = $periodLabels->join(', ', ' y ');
        $month = $pay->quotas->first()?->month ?? '';

        return $pay->type == 1
            ? [
                [
                    'title' => 'Pago realizado',
                    'message' => 'Tu pago por las cuotas del mes de '.$monthLabel
                    .' fue realizado, el personal de administración lo validará en breve.',
                    'url' => '/client/quota/details/month/'.$month,
                    'meta' => ['quota_id' => $pay->id],
                ],
                [
                    'title' => 'Pago realizado',
                    'message' => 'Se ha realizado el pago por las cuotas del mes de '.$monthLabel
                    .', Por favor validar',
                    'url' => '/admin/pay/validate/'.$pay->id,
                    'meta' => ['quota_id' => $pay->id],
                ],
            ]
            : [
                [
                    'title' => 'Pago de reserva realizado',
                    'message' => 'Tu pago por la reserva '.$bookingNumber
                        .' fue realizado, el personal de administración lo validará en breve.',
                    'url' => '/client/reserves/view/'.$pay->id,
                    'meta' => ['booking_id' => $pay->id],
                ],
                [
                    'title' => 'Pago de reserva realizado',
                    'message' => 'Se ha realizado el pago por la reserva '.$bookingNumber
                    .' Por favor validar.',
                    'url' => '/admin/pay/validate/'.$pay->id,
                    'meta' => ['booking_id' => $pay->id],
                ],
            ];
    }

    private function sendReserveNotification($pay)
    {
        $this->reserveNotificationByStatus($pay);
    }

    private function reserveNotificationByStatus($pay)
    {
        $bookingNumber = $pay->booking?->booking_number ?? '#'.$pay->id;

        $data = $pay->status == 0
            ? [
                'title' => 'Pago de reserva rechazado',
                'message' => 'Tu pago por la reserva '.$bookingNumber.' fue rechazado.',
                'url' => '/client/reserves/view/'.$pay->id,
                'meta' => [
                    'booking_id' => $pay->id,
                    'icon' => $pay->status_icon,
                ],
            ]

            : [
                'title' => 'Pago de reserva aceptado',
                'message' => 'Tu pago por la reserva '.$bookingNumber.' fue aprobada.',
                'url' => '/client/reserves/view/'.$pay->id,
                'meta' => [
                    'booking_id' => $pay->id,
                    'icon' => $pay->status_icon,
                ],
            ];

        SendNotificationJob::dispatch($pay->user_id, $data['title'], $data['message'], $data['url'], $data['meta']);
    }

    private function successReserveNotification($user, $booking)
    {
        SendNotificationJob::dispatch($user, 'Reserva creada', 'Tu reserva #'.$booking->booking_number.' fue creada.', '/client/reserves/view/'.$booking->id, [
            'booking_id' => $booking->id,
            'icon' => $booking->icon_status,
        ]);
        SendNotificationJob::dispatch(1, 'Nueva reserva', 'Se creó la reserva #'.$booking->booking_number.'.', '/admin/reserves/view/'.$booking->id, [
            'booking_id' => $booking->id,
            'icon' => $booking->icon_status,
        ]);
    }

    private function pedingToPayReserveNotification($users, $booking)
    {
        BookingPendingPayNotifier::notify($booking);
    }

    private function applyPaysFilter($query, Request $request)
    {
        $VIEW_ALL_STATUS = 9;

        // Filtro por estado
        if ($request->filled('status') && intval($request->status) !== $VIEW_ALL_STATUS) {
            $query->where('status', intval($request->status));
        }

        if ($request->filled('pay_method')) {
            $query->where('pay_method', intval($request->pay_method));
        }

        if ($request->filled('type')) {
            $query->where('type', intval($request->type));
        }

        // Filtro por búsqueda (nombre de usuario o número de departamento)
        if ($request->filled('search')) {
            $search = $request->get('search');
            $query->where(function ($q) use ($search) {
                $q->whereHas('user', fn ($uq) => $uq->where('name', 'like', '%'.$search.'%'))
                    ->orWhereHas('quotas.departament', fn ($dq) => $dq->where('number', 'like', '%'.$search.'%'));
            });
        }

        if ($request->filled('date_from')) {
            $dateFrom = Carbon::createFromFormat('d/m/Y', $request->get('date_from'))->format('Y-m-d');
            $query->whereDate('pay_date', '>=', $dateFrom);
        }
        if ($request->filled('date_to')) {
            $dateTo = Carbon::createFromFormat('d/m/Y', $request->get('date_to'))->format('Y-m-d');
            $query->whereDate('pay_date', '<=', $dateTo);
        }

        // Ordenamiento
        $validSortFields = ['created_at', 'pay_date', 'amount', 'status'];
        $sortBy = in_array($request->get('sort_by'), $validSortFields)
            ? $request->get('sort_by') : 'created_at';
        $sortDir = $request->get('sort_dir') === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortBy, $sortDir);
    }

    public function storeExpensePay(Request $request, int $expenseId)
    {
        $expense = Expense::find($expenseId);

        if (! $expense) {
            Log::warning('returnFail 404: Gasto no encontrado');

            return $this->returnFail(404, ['messageType' => 'negative',
                'message' => 'Gasto no encontrado']);
        }

        if ($expense->pay_id) {
            $existingPay = Pay::find($expense->pay_id);
            if ($existingPay && in_array($existingPay->status, [1, 2])) {
                Log::warning('returnFail 409: Este gasto ya tiene un pago registrado');

                return $this->returnFail(409, ['messageType' => 'negative',
                    'message' => 'Este gasto ya tiene un pago registrado']);
            }
        }

        $validated = Validator::make($request->all(), [
            'amount' => ['required', 'numeric'],
            'financial_account_id' => ['required', 'exists:financial_accounts,id'],
            'transaction_category_id' => ['required', 'exists:transaction_categories,id'],
            'reference' => ['nullable', 'string'],
            'pay_date' => ['required'],
            'vaucher' => ['nullable', 'file', 'max:10240'],
        ], [
            'amount.required' => 'El monto es requerido',
            'amount.numeric' => 'El monto no es válido',
            'financial_account_id.required' => 'La cuenta financiera es requerida',
            'financial_account_id.exists' => 'La cuenta financiera no es válida',
            'transaction_category_id.required' => 'La categoría de transacción es requerida',
            'transaction_category_id.exists' => 'La categoría de transacción no es válida',
            'pay_date.required' => 'La fecha de pago es requerida',
            'pay_date.before_or_equal' => 'La fecha de pago no puede ser mayor a la fecha actual',
        ]);

        if ($validated->fails()) {
            Log::warning('returnFail 422: '.$validated->errors()->first());

            return $this->returnFail(422, ['messageType' => 'negative', 'message' => $validated->errors()->first(), 'date' => now()->format('Y-m-d')]);
        }

        DB::beginTransaction();
        try {
            $pay = Pay::create([
                'user_id' => $request->user()->id,
                'expense_id' => $expenseId,
                'amount' => $request->amount,
                'reference' => $request->reference ?? null,
                'pay_id' => 'E-'.rand(1000, 9999),
                'pay_date' => date('Y-m-d', strtotime($request->pay_date)),
                'type' => 3,
                'pay_method' => null,
                'status' => 2,
            ]);

            if ($request->hasFile('vaucher')) {
                $this->uploadExpenseVaucher($pay, $request);
            }

            $expense->update(['pay_id' => $pay->id, 'status' => 3]);

            $financialAccountId = (int) $request->financial_account_id;
            $financialAccount = FinancialAccount::query()
                ->whereKey($financialAccountId)
                ->lockForUpdate()
                ->first();

            if (! $financialAccount || (int) $financialAccount->status !== 1) {
                DB::rollBack();

                Log::warning('returnFail 422: Cuenta financiera inválida o inactiva');

                return $this->returnFail(422, ['messageType' => 'negative', 'message' => 'Cuenta financiera inválida o inactiva']);
            }

            $amount = round((float) $pay->amount, 2);
            $financialAccount->current_balance = round((float) $financialAccount->current_balance - $amount, 2);
            $financialAccount->save();

            $transaction = Transaction::create([
                'financial_account_id' => $financialAccount->id,
                'transaction_category_id' => (int) $request->transaction_category_id,
                'pay_id' => $pay->id,
                'expense_id' => $expenseId,
                'amount' => $amount,
                'date' => now()->toDateString(),
                'reference' => (string) $pay->reference,
                'description' => sprintf('Egreso pago de gasto #%s', $pay->pay_id),
                'status' => 1,
                'type' => 2,
            ]);

            DB::commit();

            $pay->refresh()->load(['expense', 'user']);

            return $this->returnSuccess(200, [
                'pay' => $pay,
                'transaction' => $transaction,
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error($e);

            return $this->returnFail(500, ['messageType' => 'negative', 'message' => 'Error al registrar el pago del gasto']);
        }
    }

    public function updateExpensePay(Request $request, int $payId)
    {
        $pay = Pay::with(['financialTransaction', 'expense'])->find($payId);

        if (! $pay) {
            Log::warning('returnFail 404: Pago no encontrado');

            return $this->returnFail(404, ['messageType' => 'negative', 'message' => 'Pago no encontrado']);
        }

        if ((int) $pay->type !== 3) {
            Log::warning('returnFail 403: Este pago no es de tipo gasto');

            return $this->returnFail(403, ['messageType' => 'negative', 'message' => 'Este pago no es de tipo gasto']);
        }

        $validated = Validator::make($request->all(), [
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reference' => ['nullable', 'string'],
            'pay_date' => ['required'],
            'change_description' => ['required', 'string', 'min:5', 'max:1000'],
            'vaucher' => ['nullable', 'file', 'max:10240'],
        ], [
            'amount.required' => 'El monto es requerido',
            'amount.numeric' => 'El monto no es válido',
            'amount.min' => 'El monto debe ser mayor a cero',
            'pay_date.required' => 'La fecha de pago es requerida',
            'change_description.required' => 'El motivo del cambio es obligatorio',
            'change_description.min' => 'El motivo del cambio debe tener al menos 5 caracteres',
            'change_description.max' => 'El motivo del cambio no puede exceder 1000 caracteres',
        ]);

        if ($validated->fails()) {
            Log::warning('returnFail 422: '.$validated->errors()->first());

            return $this->returnFail(422, ['messageType' => 'negative', 'message' => $validated->errors()->first()]);
        }

        DB::beginTransaction();
        try {
            $oldAmount = round((float) $pay->amount, 2);
            $newAmount = round((float) $request->amount, 2);
            $amountDiff = round($newAmount - $oldAmount, 2);

            $pay->update([
                'amount' => $newAmount,
                'reference' => $request->reference ?? $pay->reference,
                'pay_date' => date('Y-m-d', strtotime($request->pay_date)),
                'change_description' => $request->change_description,
            ]);

            if ($request->hasFile('vaucher')) {
                $this->uploadExpenseVaucher($pay, $request);
            }

            // Ajustar la transacción financiera y el saldo de la cuenta
            $transaction = $pay->financialTransaction;
            if ($transaction && $amountDiff !== 0.0) {
                $financialAccount = FinancialAccount::query()
                    ->whereKey($transaction->financial_account_id)
                    ->lockForUpdate()
                    ->first();

                if ($financialAccount) {
                    // Los pagos de gastos son egresos (restan del saldo)
                    $financialAccount->current_balance = round(
                        (float) $financialAccount->current_balance - $amountDiff,
                        2
                    );
                    $financialAccount->save();
                }

                $transaction->update([
                    'amount' => $newAmount,
                    'reference' => (string) ($request->reference ?? $pay->reference),
                ]);
            }

            DB::commit();

            $pay->refresh()->load([
                'expense.provider',
                'user',
                'financialTransaction.financialAccount',
                'financialTransaction.transactionCategory',
            ]);

            return $this->returnSuccess(200, ['pay' => $pay]);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error($e);

            return $this->returnFail(500, ['messageType' => 'negative', 'message' => 'Error al actualizar el pago del gasto']);
        }
    }

    private function uploadExpenseVaucher(Pay $pay, Request $request)
    {
        if (! $request->hasFile('vaucher')) {
            return null;
        }

        $rand = rand(1000000, 9999999);
        $fileName = trim(str_replace(' ', '_', $pay->id));
        $originalName = $request->file('vaucher')->getClientOriginalName();
        $extension = pathinfo($originalName, PATHINFO_EXTENSION) ?: $request->file('vaucher')->extension();
        $path = "/public/images/vaucher/{$rand}_{$fileName}.{$extension}";
        $folder = public_path().'/images/vaucher/';

        if (! is_dir($folder)) {
            mkdir($folder, 0755, true);
        }

        $request->file('vaucher')->move($folder, basename($path));

        $pay->vaucher = $path;
        $pay->save();

        return $path;
    }

    private function incrementChargeInstallments(array $quotaIds): void
    {
        $chargeIds = DB::table('charge_quota')
            ->whereIn('quota_id', $quotaIds)
            ->pluck('department_charge_id')
            ->unique();

        foreach ($chargeIds as $chargeId) {
            DB::table('department_charges')
                ->where('id', $chargeId)
                ->where('status', 1)
                ->whereRaw('paid_installments < installments')
                ->increment('paid_installments');

            $charge = DepartmentCharge::find($chargeId);
            if ($charge && $charge->fresh()->isFinished()) {
                $charge->update(['status' => 2]);
            }
        }

        $multaIds = DB::table('multa_quota')
            ->whereIn('quota_id', $quotaIds)
            ->pluck('multa_id')
            ->unique();

        foreach ($multaIds as $multaId) {
            DB::table('multas')
                ->where('id', $multaId)
                ->where('status', 1)
                ->whereRaw('paid_installments < installments')
                ->increment('paid_installments');

            $multa = Multa::find($multaId);
            if ($multa && $multa->fresh()->isFinished()) {
                $multa->update(['status' => 2]);
            }
        }
    }
}
