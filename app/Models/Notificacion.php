<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Notificacion extends Model
{
    protected $table = 'notificacions';

    protected $fillable = [
        'tipo',
        'texto',
        'leida',
        'pedido_id',
    ];

    protected function casts(): array
    {
        return [
            'leida' => 'boolean',
        ];
    }
}