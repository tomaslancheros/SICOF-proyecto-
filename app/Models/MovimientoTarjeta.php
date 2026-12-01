<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MovimientoTarjeta extends Model
{
    protected $fillable = [
        'tarjeta_id',
        'tipo',
        'monto',
        'referencia',
    ];

    public function tarjeta()
    {
        return $this->belongsTo(Tarjeta::class);
    }
}