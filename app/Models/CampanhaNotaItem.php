<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CampanhaNotaItem extends Model
{
    protected $table = 'campanha_nota_itens';

    public $timestamps = false;

    protected $fillable = ['nota_id', 'ordem', 'descricao', 'quantidade', 'custo_unitario', 'gtin', 'referencia_fornecedor'];

    protected $casts = [
        'quantidade'     => 'float',
        'custo_unitario' => 'float',
    ];
}
