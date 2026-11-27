<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExpedienteArticulo extends Model
{
    protected $table = 'expediente_articulos';

    protected $primaryKey = 'expediente_id';

    public $incrementing = false;

    protected $fillable = [
        'expediente_id',
        'titulo',
        'revista',
        'base_indexadora',
        'bases_indexadoras',
        'cuartil',
        'monto_solicitado',
        'doi',
        'fecha_aceptacion',
    ];

    protected function casts(): array
    {
        return [
            'monto_solicitado' => 'decimal:2',
            'bases_indexadoras' => 'array',
            'fecha_aceptacion' => 'date',
        ];
    }

    public function expediente()
    {
        return $this->belongsTo(Expediente::class, 'expediente_id');
    }

    public function getBasesIndexadorasAttribute($value): array
    {
        $bases = $value ? json_decode($value, true) : null;

        return is_array($bases) && count($bases) > 0
            ? $bases
            : ($this->base_indexadora ? [$this->base_indexadora] : []);
    }
}
