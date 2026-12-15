<?php

namespace App\Http\Requests;

use App\Models\Expediente;
use App\Models\PlantillaSeleccionada;
use App\Models\TipoDocumentoPlantilla;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GenerarCartaVrinRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $expediente = $this->route('expediente');
        $carta = $expediente instanceof Expediente ? $expediente->opinionTecnica : null;
        if ($carta !== null) {
            $this->merge(['carta_calidad' => 'CARTA N° '.$carta->codigo]);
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
            'version_actual' => [$this->isMethod('PUT') ? 'required' : 'sometimes', 'integer', 'min:1'],
            'numero' => ['required', 'integer', 'min:1'],
            'anio' => ['required', 'integer', 'between:2020,2100'],
            'fecha' => ['required', 'date'],
            'ciudad' => ['nullable', 'string', 'max:60'],
            'registro_mp_numero' => ['nullable', 'string', 'max:30'],
            'carta_docente_registro_numero' => ['nullable', 'string', 'max:80'],
            'carta_docente_registro_fecha' => [Rule::requiredIf(fn (): bool => $this->requiereFechaRegistroDocente()), 'nullable', 'date'],
            'asunto' => ['nullable', 'string', 'max:255'],
            'carta_calidad' => [Rule::requiredIf(fn (): bool => $this->requiereToken('CARTA_CALIDAD')), 'nullable', 'string', 'max:160'],
            'fecha_carta_especialista_investigacion' => ['required', 'date'],
            'registro_mp_calidad' => [Rule::requiredIf(fn (): bool => $this->requiereToken('REGISTRO_MESA_PARTES_CALIDAD')), 'nullable', 'string', 'max:80'],
            'fecha_aceptacion' => ['nullable', 'date'],
        ];
    }

    public function messages(): array
    {
        return [
            'numero.required' => 'El número de carta es obligatorio.',
            'numero.integer' => 'El número de carta debe ser entero.',
            'numero.min' => 'El número de carta debe ser mayor que cero.',
            'anio.required' => 'El año de la carta es obligatorio.',
            'anio.between' => 'El año de la carta no es válido.',
            'fecha.required' => 'La fecha de emisión de la carta es obligatoria.',
            'fecha.date' => 'La fecha de emisión no es válida.',
            'registro_mp_numero.max' => 'El registro de mesa de partes no puede superar los 30 caracteres.',
            'carta_docente_registro_numero.max' => 'El registro de la carta docente no puede superar los 80 caracteres.',
            'carta_docente_registro_fecha.date' => 'La fecha de registro de la carta docente no es válida.',
            'carta_docente_registro_fecha.required' => 'La fecha de registro de la carta docente es obligatoria para completar el año de esta plantilla.',
            'carta_calidad.required' => 'La carta de Calidad es obligatoria para esta plantilla.',
            'fecha_carta_especialista_investigacion.required' => 'La fecha de la carta del especialista de investigación es obligatoria.',
            'registro_mp_calidad.required' => 'El registro de Calidad es obligatorio para esta plantilla.',
        ];
    }

    private function requiereToken(string $token): bool
    {
        $tipoId = TipoDocumentoPlantilla::where('codigo', 'CARTA')->value('id');
        $seleccion = PlantillaSeleccionada::where('modulo', 'ARTICULOS')
            ->where('tipo_documento_id', $tipoId)
            ->with('plantilla')
            ->first();

        return in_array($token, $seleccion?->plantilla?->tokens ?? [], true);
    }

    private function requiereFechaRegistroDocente(): bool
    {
        $expediente = $this->route('expediente');

        return $this->requiereToken('ANIO')
            && (! $expediente instanceof Expediente || $expediente->carta_docente_registro_fecha === null);
    }
}
