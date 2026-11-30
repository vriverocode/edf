<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Unit;
use App\Models\UnitTenant;
use App\Models\Quota;
use App\Models\Rol;
use App\Models\User;
use App\Services\MonthlyQuotaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class UnitController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function paginationUnit(Request $request)
    {
        // Por defecto busca tipo 1 (Unidades)
        $type = $request->input('type', 1);
        $search = trim((string) $request->query('search', ''));
        $number = trim((string) $request->query('number', ''));

        $units = Unit::with('owner')
            ->where('type', $type)
            ->when($number !== '', fn ($q) => $q->where('number', 'like', "%{$number}%"))
            ->when($search !== '', fn ($q) => $q->whereHas('owner', fn ($o) => $o->where('name', 'like', "%{$search}%")))
            ->paginate(15);

        return $this->returnSuccess(200, $units);
    }

    /**
     * Display a listing of the resource.
     */
    public function unitsByFind(Request $request)
    {
        $units = Unit::with('owner');
        if ($request->find == 'available') {
            $units->where('user_id', null);
            if ($request->has('type')) {
                $units->where('type', $request->type);
            }
        }
        if ($request->find == 'allWithUser') {
            $units->where('user_id', '!=', null);
        }
        if ($request->find == 'all') {
            if ($request->has('type')) {
                $units->where('type', $request->type);
            }
            $units->withCount(['peoples as residents_count' => function ($query) {
                $query->whereIn('type', [Rol::INQUILINO, Rol::FAMILIAR]);
            }]);
        }
        // if ($request->find == 'allUnitWithoutReadingThisMonth') {
        //     $month = (int) $request->input('month', now()->month);
        //     $year = (int) $request->input('year', now()->year);

        //     if ($request->filled('type')) {
        //         $units->where('type', $request->type);
        //     } else {
        //         $units->whereIn('type', [Unit::TYPE_LAUNDRY, Unit::TYPE_APARTMENT]);
        //     }

        //     $units->whereDoesntHave('waterReadings', function ($query) use ($month, $year) {
        //         $query->where('month', $month)
        //             ->where('year', $year);
        //     });
        // }

        $units->orderBy('type')
            ->orderByRaw("CAST(SUBSTRING_INDEX(number, '-', -1) AS UNSIGNED) ASC")
            ->orderBy('number');

        return $this->returnSuccess(200, $units->get());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function storeUnit(Request $request)
    {
        $validated = $this->validateFieldsFromInput($request->all());
        if (count($validated) > 0) {
            return $this->returnFail(400, $validated[0]);
        }

        Unit::create([
            'number' => $request->number,
            'address' => $request->address,
            'block' => $request->block,
            'area' => $request->area ?? 0, // Si es nulo, guardamos 0
            'floor' => $request->floor ?? 'N/A', // Si es nulo
            'description' => $request->description,
            'participation_percentage' => $request->participation_percentage,
            'type' => $request->type ?? 1,
            'rent_type' => $request->rent_type ?? 0,
            'is_for_test' => $request->is_for_test ?? 0,
        ]);

        return $this->returnSuccess(200, 'Creado con éxito');
    }

    public function getUnitById($id)
    {
        $unit = Unit::with(['owner'])->find($id);

        if (! $unit) {
            return $this->returnFail(400, 'Unidad no encontrada');
        }

        return $this->returnSuccess(200, $unit);
    }

    public function assignUnit(Request $request)
    {
        $authUser = $request->user();
        if (! in_array($authUser->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN])) {
            return $this->returnFail(403, 'Solo los administradores pueden asignar unidades');
        }

        $targetUser = User::find($request->input('user'));
        if (! $targetUser) {
            return $this->returnFail(404, 'Usuario no encontrado');
        }

        $unit = Unit::find($request->unitId);
        if (! $unit) {
            return $this->returnFail(404, 'Unidad no encontrada');
        }

        $removeResidents = $request->boolean('remove_residents');

        DB::transaction(function () use ($unit, $targetUser, $removeResidents) {
            if ($removeResidents) {
                $pivots = UnitTenant::where('unit_id', $unit->id)
                    ->whereIn('type', [Rol::INQUILINO, Rol::FAMILIAR])
                    ->get();

                if ($pivots->isNotEmpty()) {
                    $pivotIds = $pivots->pluck('id');

                    Quota::whereIn('unit_tenant_id', $pivotIds)
                        ->where('status', 1)
                        ->update(['unit_tenant_id' => null]);

                    foreach ($pivots->pluck('user_id')->unique() as $residentId) {
                        if ((int) $residentId === (int) $targetUser->id) {
                            continue;
                        }

                        $hasOtherUnit = UnitTenant::where('user_id', $residentId)
                            ->whereNotIn('id', $pivotIds)
                            ->exists()
                            || Unit::where('user_id', $residentId)->exists();

                        if ($hasOtherUnit) {
                            continue;
                        }

                        $resident = User::find($residentId);
                        if (! $resident) {
                            continue;
                        }

                        Booking::where('user_id', $residentId)
                            ->whereIn('status', [
                                Booking::STATUS_PENDING_PAY,
                                Booking::STATUS_PENDING_APPROVAL,
                                Booking::STATUS_SUCCESS,
                            ])
                            ->update(['status' => Booking::STATUS_CANCELLED]);

                        $resident->delete();
                    }

                    UnitTenant::whereIn('id', $pivotIds)->delete();
                    $unit->update(['tenant_pays_quota' => false]);
                }
            }

            $unit->update(['user_id' => $targetUser->id]);
        });

        return $this->returnSuccess(200, 'Asignado con éxito');
    }

    public function getUnitsByUser(Request $request)
    {
        $user = $request->user();
        $isStaff = in_array($user->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN, Rol::TRABAJADOR]);

        if ($isStaff) {
            // Admin/super-admin/trabajador: todos las unidades (selector al registrar visita)
            $units = Unit::with(['owner', 'peoples.user:name,id,status'])
                ->where('type', Unit::TYPE_APARTMENT)
                ->orderBy('number')
                ->get()
                ->map(function ($unit) {
                    $tenantUser = $unit->peoples->first(function ($people) {
                        return (int) $people->type === Rol::INQUILINO
                            && $people->user
                            && (int) $people->user->status !== 3;
                    })?->user;

                    return array_merge($unit->toArray(), [
                        'responsable' => $tenantUser?->name ?? $unit->owner?->name,
                    ]);
                });

            return $this->returnSuccess(200, $units);
        }

        $units = Unit::with(['owner', 'dueQuotas', 'peoples.user:name,id'])->where('user_id', $user->id)->get();

        if (! $units) {
            return $this->returnFail(400, 'Unidades no encontradas');
        }

        return $this->returnSuccess(200, $units);
    }

    public function getUnitsByOwnerId(Request $request, $id)
    {
        // owned_only=1: solo unidades que POSEE el usuario (todos los tipos:
        // DEP, EST, DPO, LAV), sin la rama de inquilinos. Lo usa
        // quotasMonthlyCards para acotar las cuotas al propietario.
        if ($request->query('owned_only')) {
            $owned = Unit::with('owner')
                ->where('user_id', $id)
                ->get()
                ->map(fn ($d) => (array) $d->toArray() + ['_relation' => 'owner']);

            return $this->returnSuccess(200, $owned);
        }

        $owned = Unit::with('owner')
            ->where('user_id', $id)
            ->where('type', Unit::TYPE_APARTMENT)
            ->get()
            ->map(fn ($d) => (array) $d->toArray() + ['_relation' => 'owner']);

        $tenantDeptIds = UnitTenant::where('user_id', $id)
            ->where('type', Rol::INQUILINO)
            ->pluck('unit_id');

        $asTenant = Unit::with('owner')
            ->whereIn('id', $tenantDeptIds)
            ->where('type', Unit::TYPE_APARTMENT)
            ->get()
            ->map(fn ($d) => (array) $d->toArray() + ['_relation' => 'tenant']);

        $all = $owned->keyBy('id')->merge($asTenant->keyBy('id'))->values();

        return $this->returnSuccess(200, $all);
    }

    /**
     * Update the specified resource in storage.
     */
    public function updateUnit(Request $request, $id)
    {
        $validated = $this->validateFieldsFromInput($request->all());
        if (count($validated) > 0) {
            return $this->returnFail(400, $validated[0]);
        }

        $unit = Unit::find($id);
        if (! $unit) {
            return $this->returnFail(404, 'No encontrado');
        }

        if (! $this->verifyUnitOwnership($unit)) {
            return $this->returnFail(403, 'No tienes permiso para modificar esta unidad');
        }

        $unit->update([
            'number' => $request->number,
            'address' => $request->address,
            'block' => $request->block,
            'area' => $request->area,
            'floor' => $request->floor,
            'description' => $request->description,
            'participation_percentage' => $request->participation_percentage,
            'type' => $request->type,
            'rent_type' => $request->rent_type ?? $unit->rent_type,
            'is_for_test' => $request->is_for_test ?? $unit->is_for_test,
            'tenant_pays_quota' => $request->boolean('tenant_pays_quota'),
        ]);

        return $this->returnSuccess(200, $unit);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Unit $unit)
    {
        //
    }

    public function getInhabitedUnits(Request $request)
    {
        $units = Unit::with('owner')
            ->withCount('peoples')
            ->where('type', Unit::TYPE_APARTMENT)
            ->whereNotNull('user_id');

        if ($request->filled('number')) {
            $units->where('number', 'like', "%{$request->number}%");
        }

        if ($request->filled('name')) {
            $units->whereHas('owner', fn ($q) => $q->where('name', 'like', "%{$request->name}%"));
        }

        $units = $units->paginate(15);

        return $this->returnSuccess(200, $units);
    }

    public function getUnitResidents(Request $request, $id)
    {
        $unit = Unit::with(['owner', 'peoples.user'])->find($id);
        if (! $unit) {
            return $this->returnFail(404, 'Unidad no encontrada');
        }

        $residents = [];
        // Add owner
        if ($unit->owner) {
            $ownerData = $unit->owner->toArray();
            $ownerData['type_label'] = 'Propietario';
            $ownerData['type_id'] = Rol::PROPIETARIO;
            $residents[] = $ownerData;
        }

        // Add other residents
        foreach ($unit->peoples as $people) {
            if ($people->user) {
                // Evitar duplicar al propietario si estuviera en la tabla por alguna razon
                if ($unit->user_id == $people->user_id && $people->type == Rol::PROPIETARIO) {
                    continue;
                }

                $userData = $people->user->toArray();
                $typeLabel = 'Residente';
                if ($people->type == Rol::AIRBNB) {
                    $typeLabel = 'Airbnb';
                } elseif ($people->type == Rol::PROPIETARIO) {
                    $typeLabel = 'Propietario';
                }
                $userData['type_label'] = $typeLabel;
                $userData['type_id'] = $people->type;
                $residents[] = $userData;
            }
        }

        return $this->returnSuccess(200, $residents);
    }

    private function verifyUnitOwnership($unit): bool
    {
        $user = request()->user();

        return $user->rol_id === Rol::ADMIN || $unit->user_id === $user->id;
    }

    private function validateFieldsFromInput($inputs)
    {
        $isUnit = isset($inputs['type']) && $inputs['type'] == 1;

        $rules = [
            'type' => ['required', 'in:1,2,3,4'],
            'rent_type' => ['nullable', 'integer', 'in:0,1,2,3'],
            'number' => ['required', 'regex:/^[a-z 0-9 A-Z-À-ÿ .\\-]+$/i'],
            'participation_percentage' => ['required', 'numeric'],
            'description' => ['nullable', 'regex:/^[a-z a-z 0-9 A-Z-À-ÿ ., \\-]+$/i'],
        ];

        // Validaciones estrictas solo si es Unidad
        if ($isUnit) {
            // $rules['address'] = ['required', 'regex:/^[a-z 0-9 A-Z-À-ÿ .,# &]+$/i'];
            // $rules['area'] = ['required', 'numeric'];
            // $rules['floor'] = ['required'];
            // $rules['block'] = ['nullable', 'regex:/^[a-z 0-9 A-Z À-ÿ .]+$/i'];
            $rules['address'] = ['nullable'];
            $rules['area'] = ['nullable'];
            $rules['floor'] = ['nullable'];
            $rules['block'] = ['nullable'];
        } else {
            $rules['address'] = ['nullable'];
            $rules['area'] = ['nullable'];
            $rules['floor'] = ['nullable'];
            $rules['block'] = ['nullable'];
        }

        $validator = Validator::make($inputs, $rules);

        return $validator->errors()->all();
    }

    /**
     * Permite al propietario de la unidad alternar quién paga la cuota
     * (el propietario o el inquilino), sin pasar por el update general de admin.
     */
    public function toggleTenantPaysQuota(Request $request, $id)
    {
        $unit = Unit::find($id);

        if (! $unit) {
            return $this->returnFail(404, 'Unidad no encontrada');
        }

        // Solo el propietario de la unidad puede alternar este campo
        if ($unit->user_id !== $request->user()->id) {
            return $this->returnFail(403, 'No tienes permisos para modificar esta unidad');
        }

        $tenantPays = ! $unit->tenant_pays_quota;

        $unit->update([
            'tenant_pays_quota' => $tenantPays,
        ]);

        $this->syncPendingQuotasTenantPivot($unit, $tenantPays);

        return $this->returnSuccess(200, [
            'tenant_pays_quota' => $unit->tenant_pays_quota,
        ]);
    }

    /**
     * Mantiene alineadas las cuotas pendientes con el flag dla unidad.
     * Sin esto, las cuotas ya generadas quedan con unit_tenant_id NULL
     * y el inquilino responsable no las ve en su listado.
     */
    private function syncPendingQuotasTenantPivot(Unit $unit, bool $tenantPays): void
    {
        $pivotId = $tenantPays ? MonthlyQuotaService::findActiveTenantPivotId($unit->id) : null;

        if ($tenantPays && $pivotId === null) {
            return;
        }

        Quota::where('unit_id', $unit->id)
            ->where('status', 1)
            ->update(['unit_tenant_id' => $pivotId]);
    }
}
