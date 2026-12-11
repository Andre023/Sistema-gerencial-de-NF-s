<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * O que quem pediu escolheu além do texto: a prioridade e, se quiser, a pessoa
 * do setor que precisa atender. Uma linha por pedido (ver a migration).
 */
class SolicitacaoDetalhe extends Model
{
    protected $table = 'solicitacao_detalhes';

    protected $fillable = ['solicitacao_id', 'prioridade', 'pessoa_id'];

    public function solicitacao(): BelongsTo
    {
        return $this->belongsTo(Solicitacao::class, 'solicitacao_id');
    }

    /** A pessoa que quem pediu escolheu. */
    public function pessoa(): BelongsTo
    {
        return $this->belongsTo(SolicitacaoPessoa::class, 'pessoa_id');
    }
}
