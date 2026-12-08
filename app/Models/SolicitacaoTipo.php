<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Um tipo de pedido que o setor oferece ("Acerto de estoque"…). */
class SolicitacaoTipo extends Model
{
    protected $table = 'solicitacao_tipos';

    protected $fillable = ['setor_id', 'nome', 'ativo'];

    /** O mesmo padrão do banco, para o objeto recém-criado não parecer desativado. */
    protected $attributes = ['ativo' => true];

    protected function casts(): array
    {
        return ['ativo' => 'boolean'];
    }

    public function setor(): BelongsTo
    {
        return $this->belongsTo(SolicitacaoSetor::class, 'setor_id');
    }
}
