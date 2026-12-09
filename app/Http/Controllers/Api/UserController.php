<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AirbnbRent;
use App\Models\Booking;
use App\Models\Departament;
use App\Models\Notice;
use App\Models\PeoplesXDepartaments;
use App\Models\Quota;
use App\Models\Rol;
use App\Models\User;
use App\Models\Visit;
use App\Notifications\RealtimeNotification;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function getUserById(Request $request, $id)
    {
        $user = User::with(['units', 'availableComunAreas'])->find($id);
        if (! $user) {
            return $this->returnFail(404, 'Usuario no encontrado');
        }

        $authUser = $request->user();
        if ((int) $authUser->id !== (int) $id && ! in_array($authUser->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN])) {
            $isOwnResident = PeoplesXDepartaments::where('user_id', $id)
                ->where(function ($q) use ($authUser) {
                    $q->whereHas('departament', fn ($sub) => $sub->where('user_id', $authUser->id))
                        ->orWhere('created_by', $authUser->id);
                })
                ->exists();
            if (! $isOwnResident) {
                return $this->returnFail(403, 'No autorizado');
            }
        }

        return $this->returnSuccess(200, $user);
    }

    /**
     * Devuelve el perfil completo de un usuario con todas sus relaciones.
     * Solo accesible para admin, super-admin y trabajador.
     */
    public function show(int $id)
    {
        $user = $this->loadUserDetail($id);

        if (! $user) {
            return $this->returnFail(404, 'Usuario no encontrado');
        }

        return $this->returnSuccess(200, $user);
    }

    public function getResidentDetail(Request $request, int $id)
    {
        $user = $this->loadUserDetail($id);

        if (! $user) {
            return $this->returnFail(404, 'Residente no encontrado');
        }

        if (! $this->canAccessResident($request->user(), $user)) {
            return $this->returnFail(403, 'No autorizado para ver este residente');
        }

        return $this->returnSuccess(200, $user);
    }

    private function loadUserDetail(int $id): ?User
    {
        $user = User::with([
            'rol',
            'units',
            'availableComunAreas',
            'apartaments',
            'departments.departament.owner',
            'airbnbRents' => function ($query) {
                $query->with([
                    'departament.owner',
                    'departament',
                    'creator',
                    'guest' => function ($guestQuery) {
                        $guestQuery->orderBy('date', 'asc')->orderBy('hour', 'asc');
                    },
                ])->orderByDesc('init_day');
            },
        ])->find($id);

        if (! $user) {
            return null;
        }

        if ((int) $user->rol_id === Rol::AIRBNB && $user->airbnbRents->isNotEmpty()) {
            foreach ($user->airbnbRents as $rent) {
                $rent->setAttribute('guest_count', $rent->guest->count());

                if ($rent->init_day && $rent->end_date) {
                    $start = Carbon::parse($rent->init_day)->startOfDay();
                    $end = Carbon::parse($rent->end_date)->startOfDay();

                    $rent->setAttribute('duration_days', (int) $start->diffInDays($end) + 1);
                }

                $rent->setAttribute('bookings', Booking::with('comunArea', 'pay')
                    ->where('user_id', $rent->assing_to)
                    ->where('departament_id', $rent->departament_id)
                    ->whereDate('date', '>=', $rent->init_day)
                    ->whereDate('date', '<=', $rent->end_date)
                    ->where('status', '>', 0)
                    ->orderBy('date', 'desc')
                    ->orderBy('time_from', 'asc')
                    ->get());
            }
        } else {
            $user->setAttribute('bookings', Booking::with('comunArea', 'pay')
                ->where('user_id', $user->id)
                ->orderBy('date', 'desc')
                ->orderBy('time_from', 'asc')
                ->get());
        }

        return $user;
    }

    private function canAccessResident(User $authUser, User $resident): bool
    {
        if (in_array($authUser->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN], true)) {
            return true;
        }

        if ((int) $authUser->id === (int) $resident->id) {
            return true;
        }

        return PeoplesXDepartaments::where('user_id', $resident->id)
            ->where(function ($query) use ($authUser) {
                $query->whereHas('departament', function ($subQuery) use ($authUser) {
                    $subQuery->where('user_id', $authUser->id);
                })->orWhere('created_by', $authUser->id);
            })
            ->exists();
    }

    public function store(Request $request)
    {

        $validated = $this->validateFieldsFromInput($request->all());

        if (count($validated) > 0) {
            return $this->returnFail(400, $validated[0]);
        }

        $creatorRole = request()->user()->rol_id;
        $requestedRole = $request->idRol;

        // Solo admin y super-admin pueden crear usuarios
        if (! in_array($creatorRole, [Rol::ADMIN, Rol::SUPER_ADMIN])) {
            return response()->json(['code' => 403, 'error' => 'No tienes permisos para crear usuarios'], 403);
        }

        // Solo super-admin puede crear admins o super-admins
        if (in_array($requestedRole, [Rol::ADMIN, Rol::SUPER_ADMIN]) && $creatorRole !== Rol::SUPER_ADMIN) {
            return response()->json(['code' => 403, 'error' => 'Solo el super-admin puede crear administradores'], 403);
        }

        if ((int) $request->idRol === Rol::INQUILINO
            && (int) $request->idApartament !== 0
            && $this->departmentHasActiveInquilino((int) $request->idApartament)) {
            return $this->returnFail(409, 'El departamento ya tiene un inquilino activo.');
        }

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'username' => $request->username,
            'phone' => $request->phone,
            'password' => Hash::make($request->password),
            'rol_id' => $request->idRol,
            // 'parentesco' => $request->parentesco ?? null,
            'active_time' => $request->active_time ?? null,
            'is_first_time' => 1,
        ]);
        $this->afteSaveUser($user, $request);

        return $this->returnSuccess(200, 'ok');
    }

    public function update(Request $request, $id)
    {
        $user = User::find($id);
        if (! $user) {
            return $this->returnFail(404, 'Usuario no encontrado');
        }

        $validator = Validator::make($request->all(), [
            'name' => ['nullable', 'string', 'max:255'],
            'username' => ['nullable', 'string', 'max:255', Rule::unique('users', 'username')->ignore($id)->whereNull('deleted_at')],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($id)->whereNull('deleted_at')],
            'phone' => ['nullable', 'string', 'max:20'],
            'dni' => ['nullable', 'string', 'max:10'],
            'password' => ['nullable', 'string', 'min:6'],
            'rol_id' => ['nullable', 'integer', 'in:1,2,3,4,5,6,7,8'],
        ]);

        if ($validator->fails()) {
            return $this->returnFail(422, $validator->errors()->first());
        }

        // Solo admin y super-admin pueden cambiar roles
        if ($request->has('rol_id')) {
            $currentUser = $request->user();
            if (! in_array($currentUser->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN])) {
                return $this->returnFail(403, 'No tienes permisos para cambiar el rol de usuarios');
            }

            // Solo super-admin puede asignar rol admin o super-admin
            if (in_array($request->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN]) && $currentUser->rol_id !== Rol::SUPER_ADMIN) {
                return $this->returnFail(403, 'Solo el super-admin puede asignar el rol de administrador');
            }
        }

        $data = $request->only(['name', 'username', 'email', 'phone', 'dni', 'rol_id']);
        $data = array_filter($data, fn ($v) => $v !== null && $v !== '');

        if ($request->filled('password')) {
            $data['password'] = Hash::make($request->password);
        }

        $user->update($data);

        return $this->returnSuccess(200, $data);
    }

    /**
     * Crea usuarios temporales (Airbnb) o habitantes/familiares del propietario.
     *
     * @param string tipo - 'airbnb' para alquiler temporal, 'familiar' para familiares que viven con el propietario
     * @param string name - Nombre completo
     * @param string email - Correo electrónico (único)
     * @param int idApartament - ID del departamento
     * @param string active_time - (Solo Airbnb) Fecha de fin del alquiler (Y-m-d)
     * @param string parentesco - (Solo Familiar) Relación: padre, madre, hijo, hija, cónyuge, etc.
     * @param string phone - (Opcional) Teléfono
     * @param string password - (Opcional) Si no se envía, se genera automáticamente
     */
    public function storeResidentUser(Request $request)
    {
        $validated = $this->validateTemporaryOrResidentInput($request->all());

        if (count($validated) > 0) {
            return $this->returnFail(400, $validated[0]);
        }

        // Iniciamos la transacción para asegurar integridad total
        DB::beginTransaction();

        try {
            if ($request->user()->rol_id === Rol::PROPIETARIO) {
                $departament = Departament::find($request->idApartament);
                if (! $departament || $departament->user_id !== $request->user()->id) {
                    throw new Exception('No tiene permiso para registrar usuarios en este departamento.');
                }
            }

            $tipo = $request->type;
            $isAirbnb = $tipo === 'airbnb';
            $isFamiliar = $tipo === 'familiar';
            $isInquilino = $tipo === 'inquilino';

            $rolId = Rol::FAMILIAR;
            if ($isAirbnb) {
                $rolId = Rol::AIRBNB;
            }
            if ($isInquilino) {
                $rolId = Rol::INQUILINO;
            }

            if ($isInquilino && $this->departmentHasActiveInquilino((int) $request->idApartament)) {
                throw new Exception('El departamento ya tiene un inquilino activo.');
            }

            // Preparación de credenciales
            $username = $request->username ?? Str::lower(Str::random(8)).'_'.time();
            $password = $request->password ?? Str::password(12);
            $activeTime = $isAirbnb ? strtotime($request->active_time) : null;
            $dateEnd = $isAirbnb ? strtotime($request->end_time) : null;

            // 1. Crear el Usuario principal (el que accede a la app)
            $user = User::create([
                'name' => $request->name,
                'email' => $request->email,
                'username' => $username,
                'phone' => $request->phone ?? null,
                'password' => Hash::make($password),
                'rol_id' => $rolId,
                // 'parentesco' => $isFamiliar ? $request->parentesco : null,
                'status' => $isAirbnb ? 3 : 1,
                'active_time' => $isAirbnb ? date('Y-m-d', $activeTime) : null,
                'end_time' => $isAirbnb ? date('Y-m-d', $dateEnd) : null,

            ]);

            // 2. Vincular usuario al departamento
            if ($isInquilino) {
                $this->createInquilinoRelation($user, (int) $request->idApartament);
            } else {
                PeoplesXDepartaments::create([
                    'user_id' => $user->id,
                    'departament_id' => $request->idApartament,
                    'type' => $rolId,
                    'created_by' => $request->user()->id,
                ]);
            }

            // 2.1 Restringir áreas comunes que podrá reservar (whitelist)
            $areaIds = $request->input('comun_area_ids');
            if (! empty($areaIds) && is_array($areaIds)) {
                $user->availableComunAreas()->sync(
                    collect($areaIds)->filter()->unique()->values()->all(),
                    ['created_by' => $request->user()->id]
                );
            }

            if ($isAirbnb) {
                $airbnbData = $request->input('airbnb');

                // 3. Registrar la Renta en AirbnbRent
                $rent = AirbnbRent::create([
                    'departament_id' => $request->idApartament,
                    'assing_to' => $user->id,
                    'name_to' => $airbnbData['nameTo'],
                    'created_by' => $request->user()->id,
                    'quantity' => $airbnbData['quantity'],
                    'init_day' => date('Y-m-d', strtotime($airbnbData['init_time'])),
                    'end_date' => date('Y-m-d', strtotime($airbnbData['end_time'])),
                    'status' => 1,
                ]);

                // 4. Registrar a los acompañantes como Visitas (Type 3)
                if (isset($airbnbData['guests']) && is_array($airbnbData['guests'])) {
                    foreach ($airbnbData['guests'] as $index => $guest) {
                        // 1. Creamos el registro primero, dejando la foto en null por ahora
                        $visit = Visit::create([
                            'departament_id' => $request->idApartament,
                            'created_by' => $request->user()->id,
                            'fullname' => $guest['name'],
                            'dni' => $guest['document'],
                            'type' => 3,
                            'photo' => null, // Se actualizará después
                            'date' => date('Y-m-d', strtotime($airbnbData['init_time'])),
                            'hour' => date('H:i'),
                            'status' => 1,
                            'airbnb_rent_id' => $rent->id,
                        ]);

                        // 2. Extraemos el archivo usando notación de puntos de Laravel
                        $photoFile = $request->file("airbnb.guests.{$index}.photo");

                        // 3. Si el archivo existe y es válido, llamamos a la nueva función
                        if ($photoFile && $photoFile->isValid()) {
                            $this->uploadGuestPhoto($visit, $photoFile);
                        }
                    }
                }
            }
            DB::commit();

            return $this->returnSuccess(200, [
                'message' => $isAirbnb ? 'Airbnb y acompañantes registrados' : 'Residente registrado con éxito',
                'user_id' => $user->id,
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            Log::error('Error en storeResidentUser: '.$e->getMessage());

            return $this->returnFail(500, 'No se pudo completar el registro: '.$e->getMessage());
        }
    }

    private function uploadGuestPhoto($visit, $photoFile)
    {
        $relativePath = '';
        $rand = rand(1000000, 9999999);
        $fileName = trim(str_replace(' ', '_', $visit->id));
        $originalName = $photoFile->getClientOriginalName();
        $extension = pathinfo($originalName, PATHINFO_EXTENSION) ?: $photoFile->extension();

        $imageName = "{$rand}_{$fileName}.{$extension}";

        // Ruta relativa que se guardará en la base de datos
        $relativePath = "/images/airbnb/guest/{$imageName}";

        // Ruta física absoluta en el servidor donde se moverá
        $destinationPath = public_path().'/images/airbnb/guest/';

        // Movemos el archivo a la carpeta pública
        $photoFile->move($destinationPath, $relativePath);

        // Actualizamos el registro de la visita con la ruta y guardamos
        $visit->photo = $relativePath;
        $visit->save();
    }

    /**
     * Obtiene los residentes y usuarios Airbnb registrados por el usuario autenticado (propietario).
     *
     * @param  Request  $request  - Usa request->user()->id como created_by y type para filtrar
     */
    public function getResident(Request $request)
    {
        $type = $request->query('type');

        $residentsQuery = PeoplesXDepartaments::with(['user.rol', 'departament'])
            ->where('created_by', $request->user()->id)
            ->whereHas('user');

        if ($type === 'airbnb') {
            $residentsQuery->where('type', Rol::AIRBNB);
        } elseif (in_array($type, ['resident', 'residents'], true)) {
            $residentsQuery->whereIn('type', [Rol::FAMILIAR, Rol::INQUILINO]);
        } elseif ($type === 'familiar') {
            $residentsQuery->where('type', Rol::FAMILIAR);
        } elseif ($type === 'inquilino') {
            $residentsQuery->where('type', Rol::INQUILINO);
        } else {
            $residentsQuery->whereIn('type', [Rol::FAMILIAR, Rol::AIRBNB, Rol::INQUILINO]);
        }

        $residents = $residentsQuery
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($people) {
                $typeLabel = 'Familiar';
                if ($people->type === Rol::AIRBNB) {
                    $typeLabel = 'Airbnb';
                }
                if ($people->type === Rol::INQUILINO) {
                    $typeLabel = 'Inquilino';
                }

                return [
                    'id' => $people->id,
                    'type' => $people->type,
                    'type_label' => $typeLabel,
                    'user' => $people->user,
                    'departament' => $people->departament,
                    'active_time' => $people->user?->active_time,
                    'end_time' => $people->user?->end_time,
                    // 'parentesco' => $people->user?->parentesco,
                ];
            });

        return $this->returnSuccess(200, $residents);
    }

    public function resetUser(Request $request, $userId)
    {
        if ($request->user()->rol_id !== Rol::ADMIN) {
            throw new Exception('No tiene permiso para modificar usuarios.');
        }
        $user = User::find($userId);
        if (! $user) {
            return $this->returnFail(401, 'Usuario no encontrado');
        }
        $user->update([
            'password' => Hash::make($request->password ?? '12345678'),
            'email' => null,
            'phone' => null,
            'is_first_time' => 1,
        ]);

        return $this->returnSuccess(200, 'ok');
    }

    private function validateTemporaryOrResidentInput(array $inputs): array
    {
        $userId = $inputs['id'] ?? $inputs['user_id'] ?? null;

        $rules = [
            'type' => ['required', 'in:airbnb,familiar,inquilino'],
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'email',
                Rule::unique('users', 'email')->ignore($userId)->whereNull('deleted_at'),
            ],
            'username' => [
                'required',
                'string',
                'max:255',
                Rule::unique('users', 'username')->ignore($userId)->whereNull('deleted_at'),
            ],
            'idApartament' => ['required', 'integer', 'exists:departaments,id'],
            'comun_area_ids' => ['nullable', 'array'],
            'comun_area_ids.*' => ['integer', 'exists:comun_areas,id'],
        ];

        if (($inputs['type'] ?? '') === 'airbnb') {
            $rules['active_time'] = ['required', 'date'];
            $rules['airbnb.nameTo'] = ['required', 'string'];
            $rules['airbnb.quantity'] = ['required', 'integer', 'min:1'];
            $rules['airbnb.init_time'] = ['required', 'date'];
            $rules['airbnb.end_time'] = ['required', 'date', 'after_or_equal:airbnb.init_time'];

            // Validaciones para cada acompañante
            $rules['airbnb.guests'] = ['required', 'array'];
            $rules['airbnb.guests.*.name'] = ['required', 'string'];
            $rules['airbnb.guests.*.document'] = ['required', 'string'];
            $rules['airbnb.guests.*.photo'] = ['nullable', 'image', 'max:4096']; // Max 4MB
        } elseif (($inputs['type'] ?? '') === 'familiar') {
            // $rules['parentesco'] = ['required', 'string'];
        }
        $messages = [
            'name.required' => 'El nombre es requerido',
            'email.required' => 'El email es requerido',
            'email.unique' => 'El email ya se encuetra registrado',
            'username.required' => 'El nombre de usuario es requerido',
            'username.unique' => 'El nombre de usuario ya se encuentra registrado',
            'idApartament.required' => 'El departamento es requerido',
            'active_time.required' => 'La fecha de inicio es requerida',
            'airbnb.nameTo.required' => 'El nombre del titular es requerido',
            'airbnb.quantity.required' => 'La cantidad de acompañantes es requerida',
            'airbnb.init_time.required' => 'La fecha de inicio es requerida',
            'airbnb.end_time.required' => 'La fecha de fin es requerida',
            'airbnb.end_time.after_or_equal' => 'La fecha de fin debe ser mayor o igual a la fecha de inicio',
            'airbnb.guests.required' => 'Los acompañantes son requeridos',
            'airbnb.guests.*.name.required' => 'El nombre del acompañante es requerido',
            'airbnb.guests.*.document.required' => 'El documento del acompañante es requerido',
            'airbnb.guests.*.photo.required' => 'La foto del acompañante es requerida',
        ];
        $validator = Validator::make($inputs, $rules, $messages);

        return $validator->fails() ? $validator->errors()->all() : [];
    }

    private function afteSaveUser($user, $request)
    {
        if ($request->user()->rol_id != Rol::ADMIN || (int) $request->idApartament == 0) {
            return;
        }

        if ((int) $request->idRol === Rol::INQUILINO) {
            $this->createInquilinoRelation($user, (int) $request->idApartament);

            return;
        }

        Departament::find($request->idApartament)->update([
            'user_id' => $user->id,
        ]);
    }

    private function departmentHasActiveInquilino(int $departamentId): bool
    {
        return PeoplesXDepartaments::where('departament_id', $departamentId)
            ->where('type', Rol::INQUILINO)
            ->whereHas('user', fn ($q) => $q->where('status', '!=', 3)->whereNull('deleted_at'))
            ->exists();
    }

    private function createInquilinoRelation(User $user, int $departamentId): void
    {
        $departament = Departament::find($departamentId);

        PeoplesXDepartaments::create([
            'user_id' => $user->id,
            'departament_id' => $departamentId,
            'type' => Rol::INQUILINO,
            'created_by' => $departament->user_id,
        ]);
    }

    public function getOwners(Request $request)
    {
        $query = User::with(['units', 'rol']);

        if ($request->filled('rol')) {
            $query->where('rol_id', $request->integer('rol'));
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhereHas('units', fn ($u) => $u->where('number', 'like', "%{$search}%"));
            });
        }

        $query->orderBy('name', 'asc');

        if ($request->boolean('paginate', true)) {
            $perPage = $request->integer('per_page', 15);
            $owners = $query->paginate($perPage);
        } else {
            $owners = $query->get();
        }

        return $this->returnSuccess(200, $owners);
    }

    public function getOwnersWithoutApartment()
    {
        $owners = User::with('rol')
            ->whereIn('rol_id', [Rol::PROPIETARIO, Rol::PARCIAL])
            // ->whereDoesntHave('apartaments')
            ->orderBy('name', 'asc')
            ->get();

        return $this->returnSuccess(200, $owners);
    }

    public function getUsersOptions()
    {
        $users = User::select('id', 'name')
            ->orderBy('name', 'asc')
            ->whereIn('rol_id', [Rol::PROPIETARIO, Rol::FAMILIAR, Rol::AIRBNB, Rol::INQUILINO, Rol::PARCIAL])
            ->get();

        $userIds = $users->pluck('id');

        $ownedByUser = Departament::with('owner:id,name')
            ->whereIn('user_id', $userIds)
            ->get()
            ->groupBy('user_id');

        $tenantPivots = PeoplesXDepartaments::with('departament.owner:id,name')
            ->whereIn('user_id', $userIds)
            ->where('type', Rol::INQUILINO)
            ->get()
            ->groupBy('user_id');

        $users->each(function (User $user) use ($ownedByUser, $tenantPivots) {
            $owned = ($ownedByUser->get($user->id) ?? collect())->map(fn (Departament $d) => [
                'id' => $d->id,
                'number' => $d->number,
                'inter_number' => $d->inter_number,
                'type' => $d->type,
                'type_label' => $d->type_label,
                'block' => $d->block,
                'tenant_pays_quota' => (bool) $d->tenant_pays_quota,
                'relation' => 'owner',
            ]);

            $tenanted = ($tenantPivots->get($user->id) ?? collect())
                ->map(fn (PeoplesXDepartaments $p) => $p->departament)
                ->filter()
                ->map(fn (Departament $d) => [
                    'id' => $d->id,
                    'number' => $d->number,
                    'inter_number' => $d->inter_number,
                    'type' => $d->type,
                    'type_label' => $d->type_label,
                    'block' => $d->block,
                    'relation' => 'tenant',
                ]);

            $units = $owned->values()
                ->concat($tenanted->values())
                ->unique('id')
                ->values();

            $user->setAttribute('units', $units);
        });

        return $this->returnSuccess(200, $users);
    }

    public function getCountPendingsForAdmin()
    {
        $user = request()->user();
        if ($user->rol_id != Rol::ADMIN && $user->rol_id != Rol::SUPER_ADMIN) {
            return response()->json(['code' => 403, 'error' => 'No autorizado'], 403);
        }

        $noticeTypeForAnnunce = 2;
        $waitStatus = [
            'reserve' => 2,
            'announces' => 1,
        ];
        $reservesPendings = Booking::where('status', $waitStatus['reserve'])->get();
        $announcesPendings = Notice::where('status', $waitStatus['announces'])
            ->where('type', $noticeTypeForAnnunce)->get();

        return $this->returnSuccess(200, [
            'reserves' => $reservesPendings,
            'announces' => $announcesPendings,
        ]);
    }

    public function getAllUserWithPublish()
    {
        $users = User::whereHas('announces')->get();

        return $this->returnSuccess(200, $users);
    }

    private function validateFieldsFromInput($inputs)
    {
        $rules = [
            'name' => ['required', 'regex:/^[a-zA-Z-À-ÿ .]+$/i'],
            'email' => ['nullable', 'email', Rule::unique('users', 'email')->whereNull('deleted_at')],
            'username' => ['required', Rule::unique('users', 'username')->whereNull('deleted_at'), 'regex:/^[a-zA-Z-À-ÿ0-9 .]+$/i'],
            'password' => ['required', 'min:8'],
            'idRol' => ['required', 'integer', 'in:1,2,3,4,5,6,7,8'],

        ];
        $messages = [
            'name.required' => 'El nombre es requerido.',
            'name.regex' => 'Nombre no valido',
            'email.required' => 'El email es requerido.',
            'email.unique' => 'El email ya esta registrado.',
            'email.email' => 'Email no valido',
            'username.required' => 'Nombre de usuario es requerido',
            'username.unique' => 'Nombre de usuario ya esta registrado.',
            'username.regex' => 'Nombre de usuario no valido',
            'password.required' => 'La contraseña es requerida',
            'password.min' => 'La contraseña debe tener un minimo de 8 caracteres',
            'idRol.required' => 'El rol es requerido.',
            'idRol.integer' => 'El rol debe ser un número entero.',
            'idRol.in' => 'El rol seleccionado no es válido.',
        ];

        $validator = Validator::make($inputs, $rules, $messages)->errors();

        return $validator->all();
    }

    public function saveTokenMovile(Request $request)
    {
        try {
            $request->validate(['token' => 'required|string']);

            // Asumiendo que usas Auth
            $user = $request->user();
            $user->update(['device_token' => $request->token]);
        } catch (Exception $th) {
            return $this->returnFail(400, $th->getMessage());
            // throw $th;
        }

        return $this->returnSuccess(200, 'ok');
    }

    public function pruebaRealtimeNotification()
    {
        $user = User::find(3);
        try {
            $user->notify(new RealtimeNotification(
                title: 'Notificación de prueba',
                message: 'Esta es una notificación en tiempo real de prueba.',
                url: '/',
                meta: [
                    'icon' => 'eva-bell-outline',
                ]
            ));

            return $this->returnSuccess(200, 'Notificación enviada');
        } catch (Exception $e) {
            return $this->returnFail(500, $e->getMessage());
        }
    }

    public function setAvailableComunAreaToReserve(Request $request, $id)
    {
        $user = User::find($id);
        if (! $user) {
            return $this->returnFail(404, 'Usuario no encontrado');
        }

        $authUser = $request->user();
        if ($authUser->rol_id === Rol::PROPIETARIO || $authUser->rol_id === Rol::PARCIAL) {
            $isOwnResident = PeoplesXDepartaments::where('user_id', $id)
                ->where(function ($q) use ($authUser) {
                    $q->whereHas('departament', fn ($sub) => $sub->where('user_id', $authUser->id))
                        ->orWhere('created_by', $authUser->id);
                })
                ->exists();
            if (! $isOwnResident) {
                return $this->returnFail(403, 'No tienes permisos para configurar las áreas de este usuario');
            }
        }

        $validator = Validator::make($request->all(), [
            'comun_area_ids' => ['nullable', 'array'],
            'comun_area_ids.*' => ['integer', 'exists:comun_areas,id'],
        ]);

        if ($validator->fails()) {
            return $this->returnFail(422, $validator->errors()->first());
        }

        try {
            $areaIds = $request->input('comun_area_ids');

            if (is_array($areaIds) && empty($areaIds)) {
                // Array vacío = sin restricciones, puede usar todas las áreas
                $user->availableComunAreas()->detach();
            } elseif (! empty($areaIds)) {
                $user->availableComunAreas()->sync(
                    collect($areaIds)->filter()->values()->all(),
                    ['created_by' => $request->user()->id]
                );
            }
        } catch (Exception $e) {
            return $this->returnFail(500, $e->getMessage());
        }

        return $this->returnSuccess(200, 'Áreas comunes actualizadas');
    }

    /**
     * Completa la configuración de primer inicio de sesión.
     * Actualiza contraseña, teléfono y desactiva la bandera is_first_time.
     */
    public function completeFirstTime(Request $request)
    {
        $user = $request->user();

        if (! $user->is_first_time) {
            return $this->returnFail(409, 'Este usuario ya completó su configuración inicial.');
        }

        $validator = Validator::make($request->all(), [
            'email' => ['required', 'email', Rule::unique('users', 'email')->whereNull('deleted_at')],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'phone' => ['required', 'string', 'min:7'],
        ], [
            'email.required' => 'El email es requerido.',
            'email.email' => 'El email no es válido.',
            'email.unique' => 'El email ya está registrado.',
            'password.required' => 'La contraseña es requerida.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
            'password.confirmed' => 'Las contraseñas no coinciden.',
            'phone.required' => 'El número de teléfono es requerido.',
            'phone.min' => 'El número de teléfono debe tener al menos 7 dígitos.',
        ]);

        if ($validator->fails()) {
            return $this->returnFail(400, $validator->errors()->first());
        }

        try {
            $user->update([
                'password' => Hash::make($request->password),
                'phone' => $request->phone,
                'email' => $request->email,
                'is_first_time' => 0,
            ]);

            return $this->returnSuccess(200, 'Configuración completada exitosamente.');
        } catch (Exception $e) {
            Log::error('Error en completeFirstTime: '.$e->getMessage());

            return $this->returnFail(500, 'Error al actualizar los datos.');
        }
    }

    /**
     * Actualiza los datos de contacto del usuario autenticado (email, teléfono, contraseña).
     */
    public function updateProfile(Request $request)
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'email' => ['required', 'email', Rule::unique('users', 'email')->ignore($user->id)->whereNull('deleted_at')],
            'phone' => ['required', 'string', 'min:7'],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
        ], [
            'email.required' => 'El correo electrónico es requerido.',
            'email.email' => 'Ingrese un correo electrónico válido.',
            'email.unique' => 'Este correo electrónico ya está en uso.',
            'phone.required' => 'El número de teléfono es requerido.',
            'phone.min' => 'El número de teléfono debe tener al menos 7 dígitos.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
            'password.confirmed' => 'Las contraseñas no coinciden.',
        ]);

        if ($validator->fails()) {
            return $this->returnFail(422, $validator->errors()->first());
        }

        try {
            $data = [
                'email' => $request->email,
                'phone' => $request->phone,
            ];

            if ($request->filled('password')) {
                $data['password'] = Hash::make($request->password);
            }

            $user->update($data);

            return $this->returnSuccess(200, 'Datos actualizados correctamente.');
        } catch (Exception $e) {
            Log::error('Error en updateProfile: '.$e->getMessage());

            return $this->returnFail(500, 'Error al actualizar los datos.');
        }
    }

    /**
     * Actualiza los datos de un residente/familiar/airbnb creado por el propietario autenticado.
     */
    public function updateResident(Request $request, int $id)
    {
        $user = User::find($id);
        if (! $user) {
            return $this->returnFail(404, 'Usuario no encontrado');
        }
        // Verificar que el usuario autenticado es el creador de este residente
        $isCreator = PeoplesXDepartaments::where('user_id', $id)
            ->where('created_by', $request->user()->id)
            ->exists();

        if (! $isCreator) {
            return $this->returnFail(403, 'No tiene permiso para editar este usuario.');
        }

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', Rule::unique('users', 'email')->ignore($user->id)->whereNull('deleted_at')],
            'phone' => ['nullable', 'string'],
            'dni' => ['nullable', 'string', 'max:10'],
            // 'parentesco' => ['nullable', 'string'],
            'password' => ['nullable', 'string', 'min:8'],
        ], [
            'name.required' => 'El nombre es requerido.',
            'email.required' => 'El c es requerido.',
            'email.email' => 'El email no es válido.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
        ]);

        if ($validator->fails()) {
            return $this->returnFail(400, $validator->errors()->first());
        }

        try {
            $data = [
                'name' => $request->name,
                'email' => $request->email,
                'phone' => $request->phone,
                'dni' => $request->dni,
                // 'parentesco' => $request->parentesco,
            ];

            if ($request->filled('password')) {
                $data['password'] = Hash::make($request->password);
            }

            $user->update($data);

            return $this->returnSuccess(200, 'Usuario actualizado con éxito.');
        } catch (Exception $e) {
            Log::error('Error en updateResident: '.$e->getMessage());

            return $this->returnFail(500, 'Error al actualizar el usuario.');
        }
    }

    /**
     * Obtiene las reservas de un residente creado por el propietario autenticado.
     */
    public function getResidentBookings(Request $request, int $userId)
    {
        // Verificar que el usuario autenticado es el creador de este residente
        $isCreator = PeoplesXDepartaments::where('user_id', $userId)
            ->where('created_by', $request->user()->id)
            ->exists();

        if (! $isCreator) {
            return $this->returnFail(403, 'No tiene permiso para ver las reservas de este usuario.');
        }

        $bookings = Booking::with('comunArea', 'pay')
            ->where('user_id', $userId)
            ->orderBy('date', 'desc')
            ->get();

        return $this->returnSuccess(200, $bookings);
    }

    public function destroy(int $id, Request $request)
    {
        $authUser = request()->user();
        $isAdmin = $authUser->rol_id === Rol::ADMIN;

        $isCreator = PeoplesXDepartaments::where('user_id', $id)
            ->where('created_by', $authUser->id)
            ->exists();

        if (! $isAdmin && ! $isCreator) {
            return response()->json(['code' => 403, 'error' => 'No autorizado'], 403);
        }

        $user = User::find($id);
        if (! $user) {
            return $this->returnFail(404, 'Usuario no encontrado');
        }

        if ($user->rol_id === Rol::ADMIN) {
            return $this->returnFail(400, 'No se puede eliminar un usuario administrador');
        }

        // Cancelar reservas pendientes (mantener el registro)
        Booking::where('user_id', $id)
            ->whereIn('status', [Booking::STATUS_PENDING_PAY, Booking::STATUS_PENDING_APPROVAL, Booking::STATUS_SUCCESS])
            ->update(['status' => Booking::STATUS_CANCELLED]);

        if ($user->rol_id == 5) {
            AirbnbRent::where('assing_to', $user->id)->get()->each(function (AirbnbRent $rent) {
                $rent->update(['status' => 4]);
                $rent->delete();
            });
        }

        // Liberar cuotas pendientes asignadas a este usuario y actualizar departamentos
        $pivotRecords = PeoplesXDepartaments::where('user_id', $id)->get();
        if ($pivotRecords->isNotEmpty()) {
            $pivotIds = $pivotRecords->pluck('id');
            Quota::whereIn('peoples_x_departments_id', $pivotIds)
                ->where('status', 1)
                ->update(['peoples_x_departments_id' => null]);

            $deptIds = $pivotRecords->pluck('departament_id')->unique();
            foreach ($deptIds as $deptId) {
                $hasOtherActiveTenant = PeoplesXDepartaments::where('departament_id', $deptId)
                    ->where('user_id', '!=', $id)
                    ->where('type', Rol::INQUILINO)
                    ->whereHas('user', fn ($q) => $q->whereNull('deleted_at')->where('status', '!=', 3))
                    ->exists();

                if (! $hasOtherActiveTenant) {
                    Departament::where('id', $deptId)->update(['tenant_pays_quota' => false]);
                }
            }
        }

        $user->delete();

        return $this->returnSuccess(200, 'Usuario eliminado con éxito');
    }
}
