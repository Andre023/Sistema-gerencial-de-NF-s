<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Uma nota dentro do recebimento de um caminhão (ver ChegadaRecebimento). */
class ChegadaRecebimentoNota extends Model
{
    protected $table = 'chegada_recebimento_notas';

    protected $fillable = ['recebimento_id', 'nota_id', 'chegou_em'];

    protected $casts = ['chegou_em' => 'datetime'];

    public function recebimento(): BelongsTo
    {
        return $this->belongsTo(ChegadaRecebimento::class, 'recebimento_id');
    }
}
