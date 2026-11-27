<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class GenerarOpinionTecnicaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'numero' => ['required', 'integer', 'min:1', 'max:999999'],
            'fecha' => ['required', 'date'],
            'serie' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9-]+$/'],
            'denominacion_anio' => ['required', 'string', 'max:160'],
            'saludo_destinatario' => ['required', 'string', 'max:30'],
            'destinatario' => ['required', 'string', 'max:160'],
            'cargo_destinatario' => ['required', 'string', 'max:160'],
            'firmante' => ['required', 'string', 'max:160'],
            'cargo_firmante' => ['required', 'string', 'max:160'],
        ];
    }
}
