<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Departament;
use App\Models\PeoplesXDepartaments;
use App\Models\Quota;
use App\Models\Rol;
use App\Models\User;
use App\Services\MonthlyQuotaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class DepartamentController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function paginationApartment(Request $request)
    {
        // Por defecto busca tipo 1 (Departamentos)
        $type = $request->input('type', 1);
        $search = trim((string) $request->query('search', ''));
        $number = trim((string) $request->query('number', ''));

        $departaments = Departament::with('owner')
            ->where('type', $type)
            ->when($number !== '', fn ($q) => $q->where('number', 'like', "%{$number}%"))
            ->when($search !== '', fn ($q) => $q->whereHas('owner', fn ($o) => $o->where('name', 'like', "%{$search}%")))
            ->paginate(15);

        return $this->returnSuccess(200, $departaments);
    }

    /**
     * Display a listing of the resource.
     */
    public function apartmentsByfind(Request $request)
    {
        $departaments = Departament::with('owner');
        if ($request->find == 'available') {
            $departaments->where('user_id', null);
            if ($request->has('type')) {
                $departaments->where('type', $request->type);
            }
        }
        if ($request->find == 'allWithUser') {
            $departaments->where('user_id', '!=', null);
        }
        if ($request->find == 'all') {
            if ($request->has('type')) {
                $departaments->where('type', $request->type);
            }
            $departaments->withCount(['peoples as residents_count' => function ($query) {
                $query->whereIn('type', [Rol::INQUILINO, Rol::FAMILIAR]);
            }]);
        }
        // if ($request->find == 'allDepartmentWithoutReadingThisMonth') {
        //     $month = (int) $request->input('month', now()->month);
        //     $year = (int) $request->input('year', now()->year);

        //     if ($request->filled('type')) {
        //         $departaments->where('type', $request->type);
        //     } else {
        //         $departaments->whereIn('type', [Departament::TYPE_LAV, Departament::TYPE_DEPARTAMENTO]);
        //     }

        //     $departaments->whereDoesntHave('waterReadings', function ($query) use ($month, $year) {
        //         $query->where('month', $month)
        //             ->where('year', $year);
        //     });
        // }

        $departaments->orderBy('type')
            ->orderByRaw("CAST(SUBSTRING_INDEX(number, '-', -1) AS UNSIGNED) ASC")
            ->orderBy('number');

        return $this->returnSuccess(200, $departaments->get());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function storeApartment(Request $request)
    {
        $validated = $this->validateFieldsFromInput($request->all());
        if (count($validated) > 0) {
            return $this->returnFail(400, $validated[0]);
        }

        Departament::create([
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

    public function getApartmentById($id)
    {
        $apartments = Departament::with(['owner'])->find($id);

        if (! $apartments) {
            return $this->returnFail(400, 'Departamento no encontrado');
        }

        return $this->returnSuccess(200, $apartments);
    }

    public function getApartmentPeople($id)
    {
        $apartment = Departament::find($id);

        if (! $apartment) {
            return $this->returnFail(404, 'Departamento no encontrado');
        }

        $labels = [
            Rol::PROPIETARIO => 'Propietario',
            Rol::INQUILINO => 'Inquilino',
            Rol::FAMILIAR => 'Familiar',
            Rol::AIRBNB => 'Airbnb',
        ];

        $people = PeoplesXDepartaments::query()
            ->with(['user' => function ($query) {
                $query->withTrashed()->select(
                    'id',
                    'name',
                    'email',
                    'phone',
                    'status',
                    'rol_id',
                    'active_time',
                    'end_time',
                    'parentesco',
                    'created_at',
                    'deleted_at'
                );
            }])
            ->where('departament_id', $id)
            ->orderByDesc('created_at')
            ->get()
            ->map(function (PeoplesXDepartaments $pivot) use ($labels) {
                $user = $pivot->user;

                return [
                    'id' => $pivot->id,
                    'type' => (int) $pivot->type,
                    'type_label' => $labels[(int) $pivot->type] ?? 'Residente',
                    'assigned_at' => $pivot->created_at,
                    'user' => $user ? [
                        'id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'phone' => $user->phone,
                        'status' => (int) $user->status,
                        'status_label' => $user->status_label,
                        'rol_id' => (int) $user->rol_id,
                        'active_time' => $user->active_time,
                        'end_time' => $user->end_time,
                        'parentesco' => $user->parentesco,
                        'created_at' => $user->created_at,
                        'deleted_at' => $user->deleted_at,
                    ] : null,
                ];
            });

        return $this->returnSuccess(200, [
            'rent_type' => (int) $apartment->rent_type,
            'rent_type_label' => $apartment->rent_type_label,
            'people' => $people,
        ]);
    }

    public function assingApartment(Request $request)
    {
        $authUser = $request->user();
        if (! in_array($authUser->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN])) {
            return $this->returnFail(403, 'Solo los administradores pueden asignar departamentos');
        }

        $targetUser = User::find($request->input('user'));
        if (! $targetUser) {
            return $this->returnFail(404, 'Usuario no encontrado');
        }

        $departament = Departament::find($request->idApartament);
        if (! $departament) {
            return $this->returnFail(404, 'Departamento no encontrado');
        }

        $removeResidents = $request->boolean('remove_residents');

        DB::transaction(function () use ($departament, $targetUser, $removeResidents) {
            if ($removeResidents) {
                $pivots = PeoplesXDepartaments::where('departament_id', $departament->id)
                    ->whereIn('type', [Rol::INQUILINO, Rol::FAMILIAR])
                    ->get();

                if ($pivots->isNotEmpty()) {
                    $pivotIds = $pivots->pluck('id');

                    Quota::whereIn('peoples_x_departments_id', $pivotIds)
                        ->where('status', 1)
                        ->update(['peoples_x_departments_id' => null]);

                    foreach ($pivots->pluck('user_id')->unique() as $residentId) {
                        if ((int) $residentId === (int) $targetUser->id) {
                            continue;
                        }

                        $hasOtherUnit = PeoplesXDepartaments::where('user_id', $residentId)
                            ->whereNotIn('id', $pivotIds)
                            ->exists()
                            || Departament::where('user_id', $residentId)->exists();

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

                    PeoplesXDepartaments::whereIn('id', $pivotIds)->delete();
                    $departament->update(['tenant_pays_quota' => false]);
                }
            }

            $departament->update(['user_id' => $targetUser->id]);
        });

        return $this->returnSuccess(200, 'Asignado con éxito');
    }

    public function getApartmentsByUser(Request $request)
    {
        $user = $request->user();
        $isStaff = in_array($user->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN, Rol::TRABAJADOR]);

        if ($isStaff) {
            // Admin/super-admin/trabajador: todos los departamentos (selector al registrar visita)
            $apartments = Departament::with(['owner', 'peoples.user:name,id,status'])
                ->where('type', Departament::TYPE_DEPARTAMENTO)
                ->orderBy('number')
                ->get()
                ->map(function ($departament) {
                    $tenantUser = $departament->peoples->first(function ($people) {
                        return (int) $people->type === Rol::INQUILINO
                            && $people->user
                            && (int) $people->user->status !== 3;
                    })?->user;

                    return array_merge($departament->toArray(), [
                        'responsable' => $tenantUser?->name ?? $departament->owner?->name,
                    ]);
                });

            return $this->returnSuccess(200, $apartments);
        }

        $apartments = Departament::with(['owner', 'dueQuotas', 'peoples.user:name,id'])->where('user_id', $user->id)->get();

        if (! $apartments) {
            return $this->returnFail(400, 'Departamentos no encontrados');
        }

        return $this->returnSuccess(200, $apartments);
    }

    public function getDepartmentsByOwnerId(Request $request, $id)
    {
        // owned_only=1: solo unidades que POSEE el usuario (todos los tipos:
        // DEP, EST, DPO, LAV), sin la rama de inquilinos. Lo usa
        // quotasMonthlyCards para acotar las cuotas al propietario.
        if ($request->query('owned_only')) {
            $owned = Departament::with('owner')
                ->where('user_id', $id)
                ->get()
                ->map(fn ($d) => (array) $d->toArray() + ['_relation' => 'owner']);

            return $this->returnSuccess(200, $owned);
        }

        $owned = Departament::with('owner')
            ->where('user_id', $id)
            ->where('type', Departament::TYPE_DEPARTAMENTO)
            ->get()
            ->map(fn ($d) => (array) $d->toArray() + ['_relation' => 'owner']);

        $tenantDeptIds = PeoplesXDepartaments::where('user_id', $id)
            ->where('type', Rol::INQUILINO)
            ->pluck('departament_id');

        $asTenant = Departament::with('owner')
            ->whereIn('id', $tenantDeptIds)
            ->where('type', Departament::TYPE_DEPARTAMENTO)
            ->get()
            ->map(fn ($d) => (array) $d->toArray() + ['_relation' => 'tenant']);

        $all = $owned->keyBy('id')->merge($asTenant->keyBy('id'))->values();

        return $this->returnSuccess(200, $all);
    }

    /**
     * Update the specified resource in storage.
     */
    public function updateApartment(Request $request, $id)
    {
        $validated = $this->validateFieldsFromInput($request->all());
        if (count($validated) > 0) {
            return $this->returnFail(400, $validated[0]);
        }

        $apartment = Departament::find($id);
        if (! $apartment) {
            return $this->returnFail(404, 'No encontrado');
        }

        if (! $this->verifyApartmentOwnership($apartment)) {
            return $this->returnFail(403, 'No tienes permiso para modificar este departamento');
        }

        $apartment->update([
            'number' => $request->number,
            'address' => $request->address,
            'block' => $request->block,
            'area' => $request->area,
            'floor' => $request->floor,
            'description' => $request->description,
            'participation_percentage' => $request->participation_percentage,
            'type' => $request->type,
            'rent_type' => $request->rent_type ?? $apartment->rent_type,
            'is_for_test' => $request->is_for_test ?? $apartment->is_for_test,
            'tenant_pays_quota' => $request->boolean('tenant_pays_quota'),
        ]);

        return $this->returnSuccess(200, $apartment);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Departament $departament)
    {
        //
    }

    public function getInhabitedDepartments(Request $request)
    {
        $departments = Departament::with('owner')
            ->withCount('peoples')
            ->where('type', Departament::TYPE_DEPARTAMENTO)
            ->whereNotNull('user_id');

        if ($request->filled('number')) {
            $departments->where('number', 'like', "%{$request->number}%");
        }

        if ($request->filled('name')) {
            $departments->whereHas('owner', fn ($q) => $q->where('name', 'like', "%{$request->name}%"));
        }

        $departments = $departments->paginate(15);

        return $this->returnSuccess(200, $departments);
    }

    public function getDepartmentResidents(Request $request, $id)
    {
        $department = Departament::with(['owner', 'peoples.user'])->find($id);
        if (! $department) {
            return $this->returnFail(404, 'Departamento no encontrado');
        }

        $residents = [];
        // Add owner
        if ($department->owner) {
            $ownerData = $department->owner->toArray();
            $ownerData['type_label'] = 'Propietario';
            $ownerData['type_id'] = Rol::PROPIETARIO;
            $residents[] = $ownerData;
        }

        // Add other residents
        foreach ($department->peoples as $people) {
            if ($people->user) {
                // Evitar duplicar al propietario si estuviera en la tabla por alguna razon
                if ($department->user_id == $people->user_id && $people->type == Rol::PROPIETARIO) {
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

    private function verifyApartmentOwnership($departament): bool
    {
        $user = request()->user();

        return $user->rol_id === Rol::ADMIN || $departament->user_id === $user->id;
    }

    private function validateFieldsFromInput($inputs)
    {
        $isDepartment = isset($inputs['type']) && $inputs['type'] == 1;

        $rules = [
            'type' => ['required', 'in:1,2,3,4'],
            'rent_type' => ['nullable', 'integer', 'in:0,1,2,3'],
            'number' => ['required', 'regex:/^[a-z 0-9 A-Z-À-ÿ .\\-]+$/i'],
            'participation_percentage' => ['required', 'numeric'],
            'description' => ['nullable', 'regex:/^[a-z a-z 0-9 A-Z-À-ÿ ., \\-]+$/i'],
        ];

        // Validaciones estrictas solo si es Departamento
        if ($isDepartment) {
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
        $apartment = Departament::find($id);

        if (! $apartment) {
            return $this->returnFail(404, 'Departamento no encontrado');
        }

        // Solo el propietario de la unidad puede alternar este campo
        if ($apartment->user_id !== $request->user()->id) {
            return $this->returnFail(403, 'No tienes permisos para modificar este departamento');
        }

        $tenantPays = ! $apartment->tenant_pays_quota;

        $apartment->update([
            'tenant_pays_quota' => $tenantPays,
        ]);

        $this->syncPendingQuotasTenantPivot($apartment, $tenantPays);

        return $this->returnSuccess(200, [
            'tenant_pays_quota' => $apartment->tenant_pays_quota,
        ]);
    }

    /**
     * Mantiene alineadas las cuotas pendientes con el flag del departamento.
     * Sin esto, las cuotas ya generadas quedan con peoples_x_departments_id NULL
     * y el inquilino responsable no las ve en su listado.
     */
    private function syncPendingQuotasTenantPivot(Departament $apartment, bool $tenantPays): void
    {
        $pivotId = $tenantPays ? MonthlyQuotaService::findActiveTenantPivotId($apartment->id) : null;

        if ($tenantPays && $pivotId === null) {
            return;
        }

        Quota::where('departament_id', $apartment->id)
            ->where('status', 1)
            ->update(['peoples_x_departments_id' => $pivotId]);
    }
}
