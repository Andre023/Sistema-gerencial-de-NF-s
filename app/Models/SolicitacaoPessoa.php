<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Quem trabalha no setor: a lista para escolher quem está fazendo. */
class SolicitacaoPessoa extends Model
{
    protected $table = 'solicitacao_pessoas';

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

    /** A conta do sistema ligada a esta pessoa (se houver). */
    public function vinculo(): HasOne
    {
        return $this->hasOne(SolicitacaoPessoaConta::class, 'pessoa_id');
    }
}
