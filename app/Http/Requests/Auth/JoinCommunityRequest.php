<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class JoinCommunityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'invitation_code' => Str::upper(trim((string) $this->input('invitation_code'))),
            'torre_bloque' => trim((string) $this->input('torre_bloque')),
            'numero_vivienda' => trim((string) $this->input('numero_vivienda')),
            'telefono_contacto' => trim((string) $this->input('telefono_contacto')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'invitation_code' => ['required', 'string', 'max:12'],
            'tipo_residente' => ['required', 'string', Rule::in(['propietario', 'inquilino'])],
            'torre_bloque' => ['nullable', 'string', 'max:100'],
            'numero_vivienda' => ['required', 'string', 'max:100'],
            'telefono_contacto' => ['required', 'string', 'max:20', 'regex:/^[0-9+\-\s()]+$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'tipo_residente.required' => 'Indica si eres propietario o inquilino.',
            'tipo_residente.in' => 'El tipo de residente no es válido.',
            'numero_vivienda.required' => 'Ingresa el número de tu casa o unidad.',
            'telefono_contacto.required' => 'Ingresa un teléfono de contacto.',
            'telefono_contacto.regex' => 'El teléfono solo puede contener números y los signos + - ( ).',
        ];
    }
}
