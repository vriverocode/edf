<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MonthlyBills;
use App\Models\Rol;
use App\Models\Unit;
use App\Models\WaterReading;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WaterReadingController extends Controller
{
    public function index(Request $request)
    {
        try {
            $validated = $request->validate([
                'month' => ['required', 'integer', 'between:1,12'],
                'year' => ['nullable', 'integer'],
                'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
                'is_common' => ['nullable', 'boolean'],
                'unit_id' => ['nullable', 'integer', 'exists:units,id'],
            ]);
        } catch (ValidationException $e) {
            return $this->returnFail(422, $e->validator->errors()->first());
        }

        $month = (int) $validated['month'];
        $year = (int) ($validated['year'] ?? now()->year);
        $perPage = (int) ($validated['per_page'] ?? 12);

        $query = WaterReading::with(['unit.owner'])
            ->join('units', 'water_readings.unit_id', '=', 'units.id')
            ->where('water_readings.month', $month)
            ->where('water_readings.year', $year)
            ->orderBy('water_readings.is_common', 'asc')
            ->orderBy('units.type', 'asc')
            ->orderByRaw("CAST(SUBSTRING_INDEX(units.number, '-', -1) AS UNSIGNED) ASC")
            ->orderBy('units.number')
            ->select('water_readings.*');

        if (isset($validated['is_common'])) {
            $query->where('is_common', (bool) $validated['is_common']);
        }

        if (isset($validated['unit_id'])) {
            $query->where('unit_id', (int) $validated['unit_id']);
        }

        $paginator = $query->paginate(20);

        $availableYears = WaterReading::query()
            ->select('year')
            ->distinct()
            ->orderBy('year', 'desc')
            ->pluck('year')
            ->values();

        return $this->returnSuccess(200, [
            'pagination' => $paginator,
            'available_years' => $availableYears,
            'filters' => [
                'month' => $month,
                'year' => $year,
            ],
        ]);
    }

    public function show(int $id)
    {
        $reading = WaterReading::with(['unit.owner'])->find($id);
        if (! $reading) {
            return $this->returnFail(404, 'Medición de agua no encontrada');
        }

        return $this->returnSuccess(200, $reading);
    }

    public function getLastByUnit(int $unitId)
    {
        $reading = WaterReading::where('unit_id', $unitId)
            ->orderBy('year', 'desc')
            ->orderBy('month', 'desc')
            ->first();

        if (! $reading) {
            return $this->returnSuccess(200, null);
        }

        return $this->returnSuccess(200, $reading);
    }

    public function getPreviousByUnit(Request $request, ?int $unitId = null)
    {
        $deptId = $unitId ?? $request->input('unit_id');

        if (! $deptId) {
            return $this->returnFail(422, 'La unidad es requerida.');
        }

        try {
            $validated = $request->validate([
                'month' => ['required', 'integer', 'between:1,12'],
                'year' => ['nullable', 'integer'],
            ]);
        } catch (ValidationException $e) {
            return $this->returnFail(422, $e->validator->errors()->first());
        }

        $month = (int) $validated['month'];
        $year = (int) ($validated['year'] ?? now()->year);

        $reading = WaterReading::where('unit_id', $deptId)
            ->where('is_common', false)
            ->where(function ($query) use ($month, $year) {
                $query->where('year', '<', $year)
                    ->orWhere(function ($q) use ($month, $year) {
                        $q->where('year', $year)
                            ->where('month', '<', $month);
                    });
            })
            ->orderBy('year', 'desc')
            ->orderBy('month', 'desc')
            ->first();

        if (! $reading) {
            $reading = WaterReading::where('unit_id', $deptId)
                ->where('is_common', false)
                ->where('is_initial', true)
                ->first();
        }

        return $this->returnSuccess(200, $reading ? (float) $reading->current_reading : null);
    }

    public function getLastCommonReading(Request $request)
    {
        try {
            $validated = $request->validate([
                'month' => ['required', 'integer', 'between:1,12'],
                'year' => ['required', 'integer'],
            ]);
        } catch (ValidationException $e) {
            return $this->returnFail(422, $e->validator->errors()->first());
        }

        $reading = WaterReading::where('is_common', true)
            ->where('month', $validated['month'])
            ->where('year', $validated['year'])
            ->orderBy('year', 'desc')
            ->orderBy('month', 'desc')
            ->first();

        return $this->returnSuccess(200, $reading);
    }

    public function consumptionByMonth(Request $request)
    {
        try {
            $validated = $request->validate([
                'month' => ['required', 'integer', 'between:1,12'],
                'year' => ['required', 'integer'],
            ]);
        } catch (ValidationException $e) {
            return $this->returnFail(422, $e->validator->errors()->first());
        }

        $month = (int) $validated['month'];
        $year = (int) $validated['year'];

        $readings = WaterReading::with('unit')
            ->where('month', $month)
            ->where('year', $year)
            ->orderBy('is_common', 'asc')
            ->orderBy('unit_id', 'asc')
            ->get()
            ->map(function ($reading) {
                return [
                    'unit_name' => $reading->is_common ? 'Área Común' : ($reading->unit->number ?? 'Sin unidad'),
                    'previous_reading' => (float) $reading->previous_reading,
                    'current_reading' => (float) $reading->current_reading,
                    'consumption' => $reading->consumption,
                    'is_common' => (bool) $reading->is_common,
                ];
            });

        $totalConsumption = round($readings->sum('consumption'), 3);

        return $this->returnSuccess(200, [
            'readings' => $readings,
            'total_consumption' => $totalConsumption,
        ]);
    }

    public function unitsWithoutReading(Request $request)
    {
        try {
            $validated = $request->validate([
                'month' => ['required', 'integer', 'between:1,12'],
                'year' => ['required', 'integer'],
            ]);
        } catch (ValidationException $e) {
            return $this->returnFail(422, $e->validator->errors()->first());
        }

        $month = (int) $validated['month'];
        $year = (int) $validated['year'];

        $units = Unit::with('owner')
            ->where('is_for_test', 0)
            ->whereIn('type', [Unit::TYPE_LAUNDRY, Unit::TYPE_APARTMENT])
            ->whereDoesntHave('waterReadings', function ($query) use ($month, $year) {
                $query->where('month', $month)
                    ->where('year', $year);
            })
            ->orderBy('type')
            ->orderByRaw("CAST(SUBSTRING_INDEX(number, '-', -1) AS UNSIGNED) ASC")
            ->orderBy('number')
            ->get();

        return $this->returnSuccess(200, $units);
    }

    public function store(Request $request)
    {
        $user = request()->user();
        if (! in_array($user->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN])) {
            return response()->json(['code' => 403, 'error' => 'No autorizado'], 403);
        }

        $isCommon = (bool) $request->input('is_common', false);
        $isInitial = (bool) $request->input('is_initial', false);

        $priceWater = MonthlyBills::where('month', $request->input('month'))->where('year', $request->input('year'))->exists()
            ? MonthlyBills::where('month', $request->input('month'))->where('year', $request->input('year'))->first()
            : 0;

        try {
            $rules = [
                'month' => ['required', 'integer', 'between:1,12'],
                'year' => ['required', 'integer'],
                'previous_reading' => $isInitial ? ['nullable', 'numeric', 'min:0'] : ['required', 'numeric', 'min:0'],
                'current_reading' => ['required', 'numeric', 'gte:previous_reading'],
                'm3_price' => ['nullable', 'numeric', 'min:0'],
                'photo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
                'is_common' => ['nullable', 'boolean'],
            ];

            $messages = [
                'month.required' => 'El mes es requerido.',
                'month.between' => 'El mes debe estar entre 1 y 12.',
                'year.required' => 'El año es requerido.',
                'previous_reading.required' => 'La lectura anterior es requerida.',
                'current_reading.required' => 'La lectura actual es requerida.',
                'current_reading.gte' => 'La lectura actual debe ser mayor o igual a la lectura anterior.',
                'photo.required' => 'La foto comprobante del medidor es requerida.',
                'photo.image' => 'El archivo debe ser una imagen válida.',
            ];

            if ($isCommon) {
                $rules['unit_id'] = ['nullable'];
                $rules['is_common'][] = Rule::unique('water_readings', 'is_common')->where(function ($query) use ($request) {
                    return $query
                        ->where('month', $request->input('month'))
                        ->where('year', $request->input('year'));
                });
                $messages['is_common.unique'] = 'Ya existe una medición de las areas comunes en el mes y año seleccionados.';
            } else {
                $rules['unit_id'] = ['required', 'integer', 'exists:units,id',
                    Rule::unique('water_readings', 'unit_id')->where(function ($query) use ($request) {
                        return $query
                            ->where('month', $request->input('month'))
                            ->where('year', $request->input('year'));
                    }),
                ];
                $messages['unit_id.required'] = 'La unidad es requerido.';
                $messages['unit_id.exists'] = 'La unidad no existe.';
                $messages['unit_id.unique'] = 'Ya existe una medición para ese unidad en el mes y año seleccionados.';
            }

            $validated = $request->validate($rules, $messages);
        } catch (ValidationException $e) {
            return $this->returnFail(422, $e->validator->errors()->first());
        }

        $previousReading = $isInitial ? 0 : ($validated['previous_reading'] ?? 0);

        $photoUrl = $this->storePhoto($request);
        $payload = [
            'unit_id' => $validated['unit_id'] ?? null,
            'month' => $validated['month'],
            'year' => $validated['year'],
            'previous_reading' => $previousReading,
            'current_reading' => $validated['current_reading'],
            'm3_price' => $priceWater->water_price_per_m3 ?? $validated['m3_price'] ?? 0,
            'amount' => ($validated['current_reading'] - $previousReading) * ($priceWater->water_price_per_m3 ?? $validated['m3_price'] ?? 0),
            'is_initial' => $isInitial,
            'is_common' => $isCommon,
        ];

        $photoColumn = $this->resolvePhotoColumn();
        if ($photoColumn && $photoUrl) {
            $payload[$photoColumn] = $photoUrl;
        }

        $reading = WaterReading::create($payload);

        return $this->returnSuccess(200, $reading->load(['unit.owner']));
    }

    public function update(Request $request, int $id)
    {
        $user = request()->user();
        if (! in_array($user->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN])) {
            return response()->json(['code' => 403, 'error' => 'No autorizado'], 403);
        }

        $reading = WaterReading::find($id);
        if (! $reading) {
            return $this->returnFail(404, 'Medición de agua no encontrada');
        }

        $isCommon = (bool) $request->input('is_common', $reading->is_common);

        $priceWater = MonthlyBills::where('month', $request->input('month'))->where('year', $request->input('year'))->exists()
            ? MonthlyBills::where('month', $request->input('month'))->where('year', $request->input('year'))->first()
            : 0;

        try {
            $rules = [
                'month' => ['required', 'integer', 'between:1,12'],
                'year' => ['required', 'integer'],
                'previous_reading' => ['required', 'numeric', 'min:0'],
                'current_reading' => ['required', 'numeric', 'gte:previous_reading'],
                'm3_price' => ['nullable', 'numeric', 'min:0'],
                'photo' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
                'is_common' => ['nullable', 'boolean'],
            ];

            $messages = [
                'month.required' => 'El mes es requerido.',
                'month.between' => 'El mes debe estar entre 1 y 12.',
                'year.required' => 'El año es requerido.',
                'previous_reading.required' => 'La lectura anterior es requerida.',
                'current_reading.required' => 'La lectura actual es requerida.',
                'current_reading.gte' => 'La lectura actual debe ser mayor o igual a la lectura anterior.',
            ];

            if ($isCommon) {
                $rules['unit_id'] = ['nullable'];
                $rules['is_common'][] = Rule::unique('water_readings', 'is_common')->where(function ($query) use ($request) {
                    return $query
                        ->where('month', $request->input('month'))
                        ->where('year', $request->input('year'));
                })->ignore($reading->id);
                $messages['is_common.unique'] = 'Ya existe una medición de las areas comunes en el mes y año seleccionados.';
            } else {
                $rules['unit_id'] = ['required', 'integer', 'exists:units,id',
                    Rule::unique('water_readings', 'unit_id')->where(function ($query) use ($request) {
                        return $query
                            ->where('month', $request->input('month'))
                            ->where('year', $request->input('year'));
                    })->ignore($reading->id),
                ];
                $messages['unit_id.required'] = 'La unidad es requerido.';
                $messages['unit_id.exists'] = 'La unidad no existe.';
                $messages['unit_id.unique'] = 'Ya existe una medición para ese unidad en el mes y año seleccionados.';
            }

            $validated = $request->validate($rules, $messages);
        } catch (ValidationException $e) {
            return $this->returnFail(422, $e->validator->errors()->first());
        }

        $payload = [
            'unit_id' => $validated['unit_id'] ?? null,
            'month' => $validated['month'],
            'year' => $validated['year'],
            'previous_reading' => $validated['previous_reading'],
            'current_reading' => $validated['current_reading'],
            'm3_price' => $validated['m3_price'] ?? $reading->m3_price ?? 0,
            'amount' => ($validated['current_reading'] - $validated['previous_reading']) * ($priceWater->water_price_per_m3 ?? $validated['m3_price'] ?? 0),
            'is_common' => $isCommon,
        ];

        $photoUrl = $this->storePhoto($request);
        $photoColumn = $this->resolvePhotoColumn();
        if ($photoColumn && $photoUrl) {
            $payload[$photoColumn] = $photoUrl;
        }

        $reading->update($payload);

        return $this->returnSuccess(200, $reading->load(['unit.owner']));
    }

    public function destroy(int $id)
    {
        $user = request()->user();
        if (! in_array($user->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN])) {
            return response()->json(['code' => 403, 'error' => 'No autorizado'], 403);
        }

        $reading = WaterReading::find($id);
        if (! $reading) {
            return $this->returnFail(404, 'Medición de agua no encontrada');
        }

        $reading->delete();

        return $this->returnSuccess(200, 'Medición eliminada con éxito');
    }

    private function resolvePhotoColumn(): ?string
    {
        foreach (['photo', 'meter_photo', 'proof_photo'] as $column) {
            if (Schema::hasColumn('water_readings', $column)) {
                return $column;
            }
        }

        return null;
    }

    private function storePhoto(Request $request): ?string
    {
        if (! $request->hasFile('photo')) {
            return null;
        }

        $photo = $request->file('photo');
        $rand = rand(1000000, 9999999);
        $originalName = $photo->getClientOriginalName();
        $extension = pathinfo($originalName, PATHINFO_EXTENSION) ?: $photo->extension();
        $name = $rand.'_'.time().'.'.$extension;
        $destination = public_path('storage/images/water-readings');
        if (! is_dir($destination)) {
            @mkdir($destination, 0775, true);
        }
        $photo->move($destination, $name);

        return "/public/storage/images/water-readings/{$name}";
    }
}
