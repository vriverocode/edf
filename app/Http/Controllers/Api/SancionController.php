<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Rol;
use App\Models\Rule;
use App\Models\Sancion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class SancionController extends Controller
{
    public function index(Request $request)
    {
        $sanciones = Sancion::with(['rule', 'departament.owner'])->orderBy('created_at', 'desc');

        if ($request->filled('departament_id')) {
            $sanciones->where('departament_id', intval($request->departament_id));
        }

        if ($request->filled('rule_id')) {
            $sanciones->where('rule_id', intval($request->rule_id));
        }

        if ($request->filled('status')) {
            $sanciones->where('status', intval($request->status));
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $sanciones->where(function ($query) use ($search) {
                $query->where('description', 'like', "%{$search}%")
                    ->orWhereHas('rule', function ($ruleQuery) use ($search) {
                        $ruleQuery->where('code', 'like', "%{$search}%")
                            ->orWhere('title', 'like', "%{$search}%");
                    })
                    ->orWhereHas('departament', function ($departmentQuery) use ($search) {
                        $departmentQuery->where('number', 'like', "%{$search}%")
                            ->orWhereHas('owner', fn ($ownerQuery) => $ownerQuery->where('name', 'like', "%{$search}%"));
                    });
            });
        }

        if ($request->filled('date_from')) {
            $sanciones->whereDate('incident_date', '>=', $request->get('date_from'));
        }

        if ($request->filled('date_to')) {
            $sanciones->whereDate('incident_date', '<=', $request->get('date_to'));
        }

        $perPage = min(100, max(1, (int) $request->get('per_page', 20)));

        return $this->returnSuccess(200, $sanciones->paginate($perPage));
    }

    public function sancionById($id)
    {
        $sancion = Sancion::with(['rule', 'departament.owner'])->find($id);

        if (! $sancion) {
            return $this->returnFail(404, 'Sanción no encontrada');
        }

        return $this->returnSuccess(200, $sancion);
    }

    public function store(Request $request)
    {
        $user = request()->user();
        if (! in_array($user->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN])) {
            return response()->json(['code' => 403, 'error' => 'No autorizado'], 403);
        }

        $validated = $this->validateFieldsFromInput($request->all());
        if (count($validated) > 0) {
            return $this->returnFail(400, $validated[0]);
        }

        $status = $request->filled('status') ? (int) $request->status : 1;
        $resolvedDate = $request->filled('resolved_date')
            ? $request->resolved_date
            : ($status === 2 ? now()->toDateString() : null);

        $sancion = Sancion::create([
            'rule_id' => $request->rule_id,
            'departament_id' => $request->departament_id,
            'description' => $request->description,
            'incident_date' => $request->incident_date,
            'status' => $status,
            'resolved_date' => $resolvedDate,
            'resolution_notes' => $request->resolution_notes,
        ]);

        return $this->returnSuccess(200, $sancion->load(['rule', 'departament.owner']));
    }

    public function update(Request $request, $id)
    {
        $user = request()->user();
        if (! in_array($user->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN])) {
            return response()->json(['code' => 403, 'error' => 'No autorizado'], 403);
        }

        $sancion = Sancion::find($id);
        if (! $sancion) {
            return $this->returnFail(404, 'Sanción no encontrada');
        }

        $validated = $this->validateFieldsFromInput($request->all(), true);
        if (count($validated) > 0) {
            return $this->returnFail(400, $validated[0]);
        }

        $data = [];
        foreach (['rule_id', 'departament_id', 'description', 'incident_date', 'resolution_notes'] as $field) {
            if ($request->has($field)) {
                $data[$field] = $request->input($field);
            }
        }

        if ($request->has('status')) {
            $data['status'] = (int) $request->status;
            if ((int) $request->status !== 2 && ! $request->has('resolved_date')) {
                $data['resolved_date'] = null;
            }
        }

        if ($request->has('resolved_date')) {
            $data['resolved_date'] = $request->resolved_date;
        } elseif (($data['status'] ?? (int) $sancion->status) === 2 && ! $sancion->resolved_date) {
            $data['resolved_date'] = now()->toDateString();
        }

        $sancion->update($data);

        return $this->returnSuccess(200, $sancion->load(['rule', 'departament.owner']));
    }

    public function deleteSancion($id)
    {
        $user = request()->user();
        if (! in_array($user->rol_id, [Rol::ADMIN, Rol::SUPER_ADMIN])) {
            return response()->json(['code' => 403, 'error' => 'No autorizado'], 403);
        }

        $sancion = Sancion::find($id);
        if (! $sancion) {
            return $this->returnFail(404, 'Sanción no encontrada');
        }

        $sancion->delete();

        return $this->returnSuccess(200, 'ok');
    }

    private function validateFieldsFromInput($inputs, $isUpdate = false)
    {
        $rules = [
            'rule_id' => ['nullable', 'integer', 'exists:rules,id'],
            'departament_id' => ['required', 'integer', 'exists:departaments,id'],
            'description' => ['required', 'string'],
            'incident_date' => ['required', 'date'],
            'status' => ['nullable', 'integer', 'in:1,2,3'],
            'resolved_date' => ['nullable', 'date'],
            'resolution_notes' => ['nullable', 'string'],
        ];

        if ($isUpdate) {
            $rules['departament_id'] = array_diff($rules['departament_id'], ['required']);
            $rules['description'] = array_diff($rules['description'], ['required']);
            $rules['incident_date'] = array_diff($rules['incident_date'], ['required']);
        }

        $messages = [
            'departament_id.required' => 'El departamento es requerido.',
            'departament_id.integer' => 'El departamento no es válido.',
            'departament_id.exists' => 'El departamento seleccionado no existe.',
            'description.required' => 'La descripción es requerida.',
            'incident_date.required' => 'La fecha del incidente es requerida.',
            'incident_date.date' => 'La fecha del incidente no es válida.',
            'rule_id.exists' => 'La norma seleccionada no existe.',
            'status.in' => 'El estado seleccionado no es válido.',
            'resolved_date.date' => 'La fecha de cumplimiento no es válida.',
        ];

        $errors = Validator::make($inputs, $rules, $messages)->errors()->all();

        if (count($errors) === 0 && ! empty($inputs['rule_id'])) {
            $isNonMonetaryRule = Rule::whereKey($inputs['rule_id'])->where('type', 1)->exists();
            if (! $isNonMonetaryRule) {
                $errors[] = 'La norma seleccionada debe ser una norma sin multa.';
            }
        }

        return $errors;
    }
}
