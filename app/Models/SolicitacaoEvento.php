<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Uma linha da história do pedido: o que aconteceu, com quem e quando. */
class SolicitacaoEvento extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'solicitacao_eventos';

    protected $fillable = ['solicitacao_id', 'tipo', 'pessoa_id', 'texto'];

    public function pessoa(): BelongsTo
    {
        return $this->belongsTo(SolicitacaoPessoa::class, 'pessoa_id');
    }
}
