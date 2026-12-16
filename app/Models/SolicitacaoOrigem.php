<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * De que setor (e de quem do setor) veio um pedido. Uma linha por pedido (ver
 * a migration). Pessoa nula: o setor pediu, mas não se sabe quem (setor sem
 * pessoas cadastradas, ou a pessoa saiu da lista e foi apagada).
 */
class SolicitacaoOrigem extends Model
{
    protected $table = 'solicitacao_origens';

    protected $fillable = ['solicitacao_id', 'setor_id', 'pessoa_id'];

    public function solicitacao(): BelongsTo
    {
        return $this->belongsTo(Solicitacao::class, 'solicitacao_id');
    }

    public function setor(): BelongsTo
    {
        return $this->belongsTo(SolicitacaoSetor::class, 'setor_id');
    }

    public function pessoa(): BelongsTo
    {
        return $this->belongsTo(SolicitacaoPessoa::class, 'pessoa_id');
    }
}
