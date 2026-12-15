<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CartaVrin extends Model
{
    protected $table = 'cartas_vrin';

    protected $primaryKey = 'expediente_id';

    public $incrementing = false;

    protected $fillable = [
        'expediente_id',
        'numero',
        'anio',
        'fecha',
        'ciudad',
        'asunto',
        'carta_calidad',
        'fecha_carta_especialista_investigacion',
        'registro_mp_calidad',
        'estado',
        'emitida_por',
    ];

    protected function casts(): array
    {
        return [
            'fecha' => 'date',
            'fecha_carta_especialista_investigacion' => 'date',
        ];
    }

    public function expediente()
    {
        return $this->belongsTo(Expediente::class, 'expediente_id');
    }

    public function emisor()
    {
        return $this->belongsTo(ActorHistorico::class, 'emitida_por');
    }
}
