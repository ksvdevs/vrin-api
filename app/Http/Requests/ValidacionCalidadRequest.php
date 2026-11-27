<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ValidacionCalidadRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('observacion'))) {
            $this->merge(['observacion' => trim($this->input('observacion'))]);
        }
    }

    public function authorize(): bool
    {
        // La autorización la maneja ExpedientePolicy en el controlador.
        return true;
    }

    public function rules(): array
    {
        return [
            'resultado' => ['required', 'in:CUMPLE,NO_CUMPLE'],
            'checklist' => ['required', 'array'],
            'checklist.revista_indexada' => ['required', 'in:cumple,no_cumple'],
            'checklist.alcance_reglamento' => ['required', 'in:cumple,no_cumple'],
            'checklist.afiliacion_universidad' => ['required', 'in:cumple,no_cumple'],
            'checklist.carta_aceptacion' => ['required', 'in:aceptada,en_revision,no_cumple'],
            'checklist.declaracion_jurada' => ['required', 'in:verificada,no_presentada'],
            'editorial_revista' => ['nullable', 'string', 'max:255'],
            'etapa_revision' => ['required_if:checklist.carta_aceptacion,en_revision', 'nullable', 'string', 'max:255'],
            'observacion' => ['nullable', 'string'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->any()) {
                return;
            }

            $checklist = $this->input('checklist');
            $todosCumplen = $checklist['revista_indexada'] === 'cumple'
                && $checklist['alcance_reglamento'] === 'cumple'
                && $checklist['afiliacion_universidad'] === 'cumple'
                && in_array($checklist['carta_aceptacion'], ['aceptada', 'en_revision'], true)
                && $checklist['declaracion_jurada'] === 'verificada';
            if (($this->input('resultado') === 'CUMPLE') !== $todosCumplen) {
                $validator->errors()->add('resultado', 'El resultado debe coincidir con los requisitos verificados.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'resultado.required' => 'El resultado de la validación es obligatorio.',
            'resultado.in' => 'El resultado debe ser CUMPLE o NO_CUMPLE.',
            'checklist.required' => 'El checklist de requisitos es obligatorio.',
            'checklist.array' => 'El checklist de requisitos no es válido.',
            'checklist.carta_aceptacion.required' => 'Debe indicar la Carta Oficial de Aceptación.',
            'checklist.carta_aceptacion.boolean' => 'El valor de la Carta Oficial de Aceptación no es válido.',
            'checklist.docente_ordinario_contratado.required' => 'Debe indicar Docente Ordinario o Contratado.',
            'checklist.docente_ordinario_contratado.boolean' => 'El valor de Docente Ordinario/Contratado no es válido.',
            'checklist.afiliacion_universidad.required' => 'Debe indicar la Afiliación a la Universidad.',
            'checklist.afiliacion_universidad.boolean' => 'El valor de Afiliación a la Universidad no es válido.',
        ];
    }
}
