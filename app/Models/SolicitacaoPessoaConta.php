<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A conta do sistema de uma pessoa da lista do setor. Uma conta, um setor:
 * user_id é único na tabela, e o vínculo some quando a pessoa sai da lista.
 */
class SolicitacaoPessoaConta extends Model
{
    protected $table = 'solicitacao_pessoa_contas';

    protected $fillable = ['pessoa_id', 'user_id'];

    public function pessoa(): BelongsTo
    {
        return $this->belongsTo(SolicitacaoPessoa::class, 'pessoa_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
