<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CartaOpinionTecnica extends Model
{
    protected $table = 'cartas_opinion_tecnica';

    protected $fillable = [
        'expediente_id', 'numero', 'anio', 'fecha', 'codigo', 'tipo', 'es_vigente',
        'destinatario', 'cargo_destinatario', 'saludo_destinatario',
        'firmante', 'cargo_firmante', 'generado_por',
    ];

    protected function casts(): array
    {
        return ['fecha' => 'date', 'es_vigente' => 'boolean'];
    }

    public function expediente()
    {
        return $this->belongsTo(Expediente::class, 'expediente_id');
    }
}
