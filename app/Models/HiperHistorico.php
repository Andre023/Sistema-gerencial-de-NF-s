<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Uma ação registrada no Hiper Compras (arquivo, só consulta). */
class HiperHistorico extends Model
{
    protected $table = 'hiper_historico';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'detalhes'  => 'array',
        'criado_em' => 'datetime',
    ];
}
