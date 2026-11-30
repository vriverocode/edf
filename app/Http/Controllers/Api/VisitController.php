<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AirbnbRent;
use App\Models\Rol;
use App\Models\Unit;
use App\Models\UnitTenant;
use App\Models\User;
use App\Models\Visit;
use App\Notifications\RealtimeNotification;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;

class VisitController extends Controller
{
    /**
     * Obtiene las visitas registradas en las unidades del usuario (como propietario o residente).
     */
    public function getVisitsByUser(Request $request)
    {
        $user = $request->user();
        $search = trim((string) $request->query('search', ''));
        $statusFilters = $this->parseStatusFilters($request->query('status', []));
        $unitId = $request->query('unit_id');
        $dateFrom = $request->query('date_from');
        $dateTo = $request->query('date_to');
        $perPage = (int) ($request->query('per_page') ?: 15);
        $ownedIds = $user->apartmentUnits()->pluck('id');
        $residentIds = UnitTenant::where('user_id', $user->id)->pluck('unit_id');
        $unitIds = $ownedIds->merge($residentIds)->unique()->values();

        $visitsQuery = Visit::with('unit')
            ->whereIn('unit_id', $unitIds)
            ->where('date', '>=', Carbon::today()->toDateString())
            ->when($unitId, function ($query) use ($unitId) {
                $query->where('unit_id', (int) $unitId);
            })
            ->when(count($statusFilters) > 0, function ($query) use ($statusFilters) {
                $query->whereIn('status', $statusFilters);
            })
            ->when($dateFrom !== null && $dateFrom !== '', function ($query) use ($dateFrom) {
                $query->where('date', '>=', $dateFrom);
            })
            ->when($dateTo !== null && $dateTo !== '', function ($query) use ($dateTo) {
                $query->where('date', '<=', $dateTo);
            })
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($subQuery) use ($search) {
                    $subQuery->where('fullname', 'like', "%{$search}%")
                        ->orWhere('dni', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhereHas('unit', function ($unitQuery) use ($search) {
                            $unitQuery->where('number', 'like', "%{$search}%");
                        });
                });
            })
            ->orderBy('date', 'asc')
            ->orderBy('hour', 'asc')
            ->orderBy('created_at', 'desc');

        $paginator = $visitsQuery->paginate($perPage);

        $visits = $paginator->map(function ($visit) {
            return [
                'id' => $visit->id,
                'fullname' => $visit->fullname,
                'dni' => $visit->dni,
                'type' => $visit->type,
                'type_label' => $visit->type_label,
                'description' => $visit->description,
                'date' => $visit->date,
                'hour' => $visit->hour,
                'unit' => $visit->unit,
                'created_at' => $visit->created_at,
                'status_label' => $visit->status_label,
                'status_color' => $visit->status_color,
            ];
        });

        return $this->returnSuccess(200, [
            'data' => $visits,
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'total' => $paginator->total(),
            'per_page' => $paginator->perPage(),
        ]);
    }

    public function storeVisit(Request $request)
    {
        $validated = $this->validateFieldsFromInput($request->all());
        if (count($validated) > 0) {
            return $this->returnFail(400, $validated[0]);
        }

        $user = $request->user();
        $isStaff = in_array($user->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN, Rol::TRABAJADOR]);

        if (! $isStaff) {
            $ownedIds = $user->apartmentUnits()->pluck('id');
            $residentIds = UnitTenant::where('user_id', $user->id)->pluck('unit_id');
            $unitIds = $ownedIds->merge($residentIds)->unique()->values();

            if (! $unitIds->contains((int) $request->unit_id)) {
                return $this->returnFail(403, 'No puedes registrar visitas para esta unidad');
            }
        }

        try {
            $visit = Visit::create([
                'unit_id' => $request->unit_id,
                'created_by' => $request->user()->id,
                'fullname' => $request->fullname,
                'dni' => $request->dni,
                'type' => (int) $request->type,
                'description' => $request->description,
                'date' => date('Y-m-d', strtotime($request->date)),
                'hour' => $request->hour,
            ]);
        } catch (Exception $e) {
            return $this->returnFail(500, $e->getMessage());
        }

        $this->sendVisitCreatedNotification($visit);

        if ($isStaff) {
            $this->sendVisitResponsibleNotification($visit, $user);
        }

        return $this->returnSuccess(200, [
            'message' => 'Visita registrada con éxito',
            'id' => $visit->id,
        ]);
    }

    /**
     * Notifica a admin, super-admin y trabajadores cuando se crea una visita.
     */
    private function sendVisitCreatedNotification(Visit $visit): void
    {
        try {
            $visit->loadMissing('unit');

            $users = User::whereIn('rol_id', [Rol::ADMIN, Rol::SUPER_ADMIN, Rol::TRABAJADOR])
                ->where('status', 1)
                ->get();

            if ($users->isEmpty()) {
                return;
            }

            $date = Carbon::parse($visit->date)->format('d/m/Y');
            $hour = $visit->hour ? ' a las '.$visit->hour : '';

            Notification::send($users, new RealtimeNotification(
                title: 'Nueva visita registrada',
                message: 'Visita de '.$visit->fullname.' - Apt. '.($visit->unit?->number ?? '-').' el '.$date.$hour.' (pendiente de llegada)',
                url: '/security/visit/list?status=1',
                meta: [
                    'visit_id' => $visit->id,
                    'unit_id' => $visit->unit_id,
                    'icon' => 'eva-person-outline',
                ]
            ));
        } catch (\Throwable $e) {
            // Silenciar errores de notificación para no romper el alta de la visita
            Log::error('Error al notificar nueva visita: '.$e->getMessage());
        }
    }

    /**
     * Notifica al responsable dla unidad (inquilino activo o propietario)
     * cuando la visita es creada por admin/super-admin/trabajador.
     */
    private function sendVisitResponsibleNotification(Visit $visit, User $creator): void
    {
        try {
            $visit->loadMissing('unit.owner');
            $unit = $visit->unit;

            if (! $unit) {
                return;
            }

            $responsible = $unit->activeTenantPivot()?->user ?: $unit->owner;

            if (! $responsible || (int) $responsible->id === (int) $creator->id) {
                return;
            }

            $date = Carbon::parse($visit->date)->format('d/m/Y');
            $hour = $visit->hour ? ' a las '.$visit->hour : '';

            $responsible->notify(new RealtimeNotification(
                title: 'Visita registrada en tu unidad',
                message: 'Se registró la visita de '.$visit->fullname.' en el Apt. '.$unit->number.' el '.$date.$hour.' (pendiente de llegada)',
                url: '/client/visits/view/'.$visit->id,
                meta: [
                    'visit_id' => $visit->id,
                    'unit_id' => $visit->unit_id,
                    'icon' => 'person',
                ]
            ));
        } catch (\Throwable $e) {
            // Silenciar errores de notificación para no romper el alta de la visita
            Log::error('Error al notificar visita al responsable dla unidad: '.$e->getMessage());
        }
    }

    /**
     * Lista de visitas para conserje/seguridad: pendientes de llegada.
     * Restringido por middleware `role:trabajador`.
     */
    public function getVisitsForSecurity(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $statusFilters = $this->parseStatusFilters($request->query('status', []));
        $unitId = $request->query('unit_id');

        $visits = Visit::with(['unit', 'airbnb'])
            ->where('airbnb_rent_id', null)
            ->when($unitId, function ($query) use ($unitId) {
                $query->where('unit_id', (int) $unitId);
            })
            ->when(count($statusFilters) > 0, function ($query) use ($statusFilters) {
                $query->whereIn('status', $statusFilters);
            })
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($subQuery) use ($search) {
                    $subQuery->where('fullname', 'like', "%{$search}%")
                        ->orWhere('dni', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhereHas('unit', function ($unitQuery) use ($search) {
                            $unitQuery->where('number', 'like', "%{$search}%");
                        });
                });
            })
            ->orderBy('date', 'asc')
            ->orderBy('hour', 'asc')
            ->orderBy('created_at', 'desc')
            ->get();

        return $this->returnSuccess(200, $visits);
    }

    public function getAirbnbForSecurity(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $statusFilters = $this->parseStatusFilters($request->query('status', []));
        $unitId = $request->query('unit_id');

        $visits = AirbnbRent::with(['guest', 'unit', 'user', 'creator'])// Pendiente de llegada
            ->when($unitId, function ($query) use ($unitId) {
                $query->where('unit_id', (int) $unitId);
            })
            ->when(count($statusFilters) > 0, function ($query) use ($statusFilters) {
                $query->whereIn('status', $statusFilters);
            })
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($subQuery) use ($search) {
                    $subQuery->where('name_to', 'like', "%{$search}%")
                        ->orWhere('quantity', 'like', "%{$search}%")
                        ->orWhereHas('unit', function ($unitQuery) use ($search) {
                            $unitQuery->where('number', 'like', "%{$search}%");
                        })
                        ->orWhereHas('guest', function ($guestQuery) use ($search) {
                            $guestQuery->where('fullname', 'like', "%{$search}%")
                                ->orWhere('dni', 'like', "%{$search}%");
                        });
                });
            })
            ->orderBy('init_day', 'asc')
            ->orderBy('created_at', 'desc')
            ->where('status', '!=', 4)
            ->where('status', '!=', 5)
            ->get();

        return $this->returnSuccess(200, $visits);
    }

    public function getVisitFilterOptionsByUser(Request $request)
    {
        $user = $request->user();
        $ownedIds = $user->apartmentUnits()->pluck('id');
        $residentIds = UnitTenant::where('user_id', $user->id)->pluck('unit_id');
        $unitIds = $ownedIds->merge($residentIds)->unique()->values();

        $units = Unit::query()
            ->whereIn('id', $unitIds)
            ->whereHas('visits')
            ->orderBy('number', 'asc')
            ->get(['id', 'number'])
            ->map(function ($unit) {
                return [
                    'label' => 'Apt. #'.$unit->number,
                    'value' => $unit->id,
                ];
            })
            ->values();

        return $this->returnSuccess(200, [
            'statuses' => $this->getVisitStatusOptions(),
            'units' => $units,
        ]);
    }

    public function getVisitFilterOptionsForSecurity(Request $request)
    {
        $units = Unit::query()
            ->whereHas('visits', function ($query) {
                $query->whereNull('airbnb_rent_id');
            })
            ->orderBy('number', 'asc')
            ->get(['id', 'number'])
            ->map(function ($unit) {
                return [
                    'label' => 'Apt. #'.$unit->number,
                    'value' => $unit->id,
                ];
            })
            ->values();

        return $this->returnSuccess(200, [
            'statuses' => $this->getVisitStatusOptions(),
            'units' => $units,
        ]);
    }

    public function getAirbnbFilterOptionsForSecurity(Request $request)
    {
        $units = Unit::query()
            ->whereHas('visits', function ($query) {
                $query->whereNotNull('airbnb_rent_id');
            })
            ->orderBy('number', 'asc')
            ->get(['id', 'number'])
            ->map(function ($unit) {
                return [
                    'label' => 'Apt. #'.$unit->number,
                    'value' => $unit->id,
                ];
            })
            ->values();

        return $this->returnSuccess(200, [
            'statuses' => [
                ['label' => 'Cancelada', 'value' => 0],
                ['label' => 'Pendiente de llegada', 'value' => 1],
                ['label' => 'Completada', 'value' => 2],
            ],
            'units' => $units,
        ]);
    }

    /**
     * Marca una visita como llegada confirmada (status = 2).
     * Restringido por middleware `role:trabajador`.
     */
    public function markVisitArrived(Request $request, int $id)
    {
        $visit = Visit::find($id);
        if (! $visit) {
            return $this->returnFail(404, 'Visita no encontrada');
        }

        $airbnbValidation = $this->validateAirbnbVisitForArrival($visit);
        if (! $airbnbValidation['valid']) {
            return $this->returnFail(400, $airbnbValidation['message']);
        }

        if ((int) $visit->status === 2) {
            $this->syncAirbnbRentStatusIfCompleted($visit);

            return $this->returnSuccess(200, [
                'message' => 'La visita ya está marcada como llegada',
                'id' => $visit->id,
                'status' => $visit->status,
                'status_label' => $visit->status_label,
                'status_color' => $visit->status_color,
            ]);
        }

        try {
            $visit->status = 2;
            $visit->arrived_date = date('Y-m-d H:i:s');
            $visit->save();
            $this->syncAirbnbRentStatusIfCompleted($visit);
            $this->sendVisitArrivedNotification($visit);
        } catch (Exception $e) {
            return $this->returnFail(500, $e->getMessage());
        }

        return $this->returnSuccess(200, [
            'message' => 'Llegada confirmada',
            'id' => $visit->id,
            'status' => $visit->status,
            'status_label' => $visit->status_label,
            'status_color' => $visit->status_color,
        ]);
    }

    private function validateAirbnbVisitForArrival(Visit $visit): array
    {
        if (! $visit->airbnb_rent_id) {
            return ['valid' => true, 'message' => null];
        }

        $airbnbRent = AirbnbRent::with('guest')->find($visit->airbnb_rent_id);
        if (! $airbnbRent) {
            return ['valid' => false, 'message' => 'La renta Airbnb asociada no existe'];
        }

        $belongsToRent = $airbnbRent->guest->contains(function ($guest) use ($visit) {
            return (int) $guest->id === (int) $visit->id;
        });

        if (! $belongsToRent) {
            return ['valid' => false, 'message' => 'La visita no pertenece a la renta Airbnb indicada'];
        }

        return ['valid' => true, 'message' => null];
    }

    private function syncAirbnbRentStatusIfCompleted(Visit $visit): void
    {
        if (! $visit->airbnb_rent_id) {
            return;
        }

        $airbnbRent = AirbnbRent::find($visit->airbnb_rent_id);
        if (! $airbnbRent) {
            return;
        }

        $pendingGuests = Visit::where('airbnb_rent_id', $visit->airbnb_rent_id)
            ->where('status', 1)
            ->count();

        if ($pendingGuests === 0) {
            $airbnbRent->update(['status' => 2]);
        }
    }

    private function sendVisitArrivedNotification(Visit $visit): void
    {
        $visit->loadMissing('unit.owner');

        $recipient = null;
        if (! empty($visit->created_by)) {
            $recipient = User::find($visit->created_by);
        }

        if (! $recipient) {
            $recipient = $visit->unit?->owner;
        }

        if (! $recipient) {
            return;
        }

        try {
            $recipient->notify(new RealtimeNotification(
                title: 'Visita confirmada',
                message: 'La llegada de '.$visit->fullname.' fue confirmada en la unidad '.($visit->unit?->number ?? '-'),
                url: '/client/visits/view/'.$visit->id,
                meta: [
                    'visit_id' => $visit->id,
                    'unit_id' => $visit->unit_id,
                    'status' => (int) $visit->status,
                ]
            ));
        } catch (\Throwable $e) {
            // Silenciar errores de notificación para no romper el flujo
        }
    }

    public function show(Request $request, int $id)
    {
        $user = $request->user();
        $ownedIds = $user->apartmentUnits()->pluck('id');
        $residentIds = UnitTenant::where('user_id', $user->id)->pluck('unit_id');
        $unitIds = $ownedIds->merge($residentIds)->unique()->values();
        $visit = Visit::with(['unit.owner', 'airbnb.guest'])->find($id);
        if (! $visit) {
            return $this->returnFail(404, 'Visita no encontrada');
        }
        if (! $unitIds->contains($visit->unit_id)) {
            return $this->returnFail(403, 'No tienes permisos para ver esta visita');
        }
        $visitData = [
            'id' => $visit->id,
            'fullname' => $visit->fullname,
            'dni' => $visit->dni,
            'type' => $visit->type,
            'type_label' => $visit->type_label,
            'description' => $visit->description,
            'date' => $visit->date,
            'hour' => $visit->hour,
            'unit' => $visit->unit,
            'created_at' => $visit->created_at,
            'status' => $visit->status,
            'status_label' => $visit->status_label,
            'status_color' => $visit->status_color,
            'arrived_date' => $visit->arrived_date,
            'airbnb' => $visit->airbnb,
        ];

        return $this->returnSuccess(200, $visitData);
    }

    public function destroy(Request $request, int $id)
    {
        $visit = Visit::find($id);

        if (! $visit) {
            return $this->returnFail(404, 'Visita no encontrada');
        }

        $user = $request->user();
        $ownedIds = $user->apartmentUnits()->pluck('id');
        $residentIds = UnitTenant::where('user_id', $user->id)->pluck('unit_id');
        $unitIds = $ownedIds->merge($residentIds)->unique()->values();

        if (! $unitIds->contains($visit->unit_id) && $user->rol_id !== Rol::ADMIN) {
            return $this->returnFail(403, 'No tienes permisos para eliminar esta visita');
        }

        try {
            $visit->delete();
        } catch (Exception $e) {
            return $this->returnFail(500, $e->getMessage());
        }

        return $this->returnSuccess(200, 'ok');
    }

    private function validateFieldsFromInput($inputs)
    {
        $rules = [
            'unit_id' => ['required', 'numeric'],
            'fullname' => ['required', 'regex:/^[a-zA-ZÀ-ÿ0-9 .\-]+$/u'],
            'dni' => ['nullable', 'regex:/^[0-9A-Za-z.\-]+$/'],
            'type' => ['required', 'numeric', 'between:1,5'],
            'date' => ['required', 'date'],
            'hour' => ['nullable', 'regex:/^[0-9]{2}:[0-9]{2}$/'],
            'description' => ['nullable', 'string'],
        ];

        $messages = [
            'unit_id.required' => 'La unidad es requerido',
            'unit_id.numeric' => 'La unidad no es válido',
            'fullname.required' => 'El nombre del visitante es requerido',
            'fullname.regex' => 'El nombre del visitante no es válido',
            'dni.required' => 'El documento de identidad es requerido',
            'dni.regex' => 'El documento de identidad no es válido',
            'type.required' => 'El tipo de visita es requerido',
            'type.numeric' => 'El tipo de visita no es válido',
            'type.between' => 'El tipo de visita no es válido',
            'date.required' => 'La fecha de la visita es requerida',
            'date.date' => 'La fecha de la visita no es válida',
            'hour.regex' => 'La hora de llegada no es válida',
        ];

        $validator = Validator::make($inputs, $rules, $messages)->errors();

        return $validator->all();
    }

    private function parseStatusFilters($statusInput): array
    {
        if (is_string($statusInput) && $statusInput !== '') {
            $statusInput = explode(',', $statusInput);
        }

        if (! is_array($statusInput)) {
            return [];
        }

        return collect($statusInput)
            ->filter(function ($value) {
                return $value !== '' && $value !== null;
            })
            ->map(function ($value) {
                return (int) $value;
            })
            ->unique()
            ->values()
            ->all();
    }

    private function getVisitStatusOptions(): array
    {
        return [
            ['label' => 'Cancelada', 'value' => 0],
            ['label' => 'Pendiente de llegada', 'value' => 1],
            ['label' => 'Llegada confirmada', 'value' => 2],
        ];
    }
}
