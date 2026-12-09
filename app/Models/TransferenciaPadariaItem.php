<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TransferenciaPadariaItem extends Model
{
    protected $table = 'padaria_transferencia_itens';

    public $timestamps = false;

    protected $fillable = ['transferencia_id', 'ordem', 'descricao', 'quantidade', 'gtin'];

    protected $casts = ['quantidade' => 'float'];
}
