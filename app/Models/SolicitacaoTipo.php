<?php

namespace App\Models;

use App\Support\Solicitacoes\FormatoDoErp;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Um tipo de pedido que o setor oferece ("Acerto de estoque"…).
 *
 * O tipo pode ter o formato do ERP (ver FormatoDoErp): a descrição vira uma
 * lista de código;quantidade no tamanho certo, e os pedidos dele saem num .txt.
 */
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

    public function formato(): HasOne
    {
        return $this->hasOne(SolicitacaoTipoFormato::class, 'tipo_id');
    }

    public function temFormatoDoErp(): bool
    {
        return $this->formato?->formato === FormatoDoErp::FORMATO;
    }

    /** Liga ou desliga o formato do ERP. Desligar não mexe nos pedidos que já existem. */
    public function usarFormatoDoErp(bool $usar): void
    {
        if ($usar) {
            $this->formato()->updateOrCreate([], ['formato' => FormatoDoErp::FORMATO]);
        } else {
            $this->formato()->delete();
        }
        $this->unsetRelation('formato');
    }
}
