<?php

namespace App\Models;

use App\Support\NombreDocente;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Docente extends Model
{
    use SoftDeletes;

    protected $table = 'docentes';

    protected $fillable = [
        'dni',
        'nombres',
        'apellido_paterno',
        'apellido_materno',
        'genero',
        'celular',
        'grado',
        'tipo_contrato',
        'categoria',
        'escuela_id',
        'email',
        'activo',
        'origen',
        'external_id',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'activo' => 'boolean',
            'synced_at' => 'datetime',
        ];
    }

    protected function nombres(): Attribute
    {
        return Attribute::make(set: fn (?string $valor): ?string => NombreDocente::normalizar($valor));
    }

    protected function apellidoPaterno(): Attribute
    {
        return Attribute::make(set: fn (?string $valor): ?string => NombreDocente::normalizar($valor));
    }

    protected function apellidoMaterno(): Attribute
    {
        return Attribute::make(set: fn (?string $valor): ?string => NombreDocente::normalizar($valor));
    }

    public function escuela()
    {
        return $this->belongsTo(Escuela::class, 'escuela_id');
    }

    public function expedientes()
    {
        return $this->hasMany(Expediente::class, 'docente_id');
    }

    public function tratamientoGenero(): ?string
    {
        return match ($this->genero) {
            'MASCULINO' => 'del',
            'FEMENINO' => 'de la',
            'OTRO' => 'de la persona',
            default => null,
        };
    }
}
