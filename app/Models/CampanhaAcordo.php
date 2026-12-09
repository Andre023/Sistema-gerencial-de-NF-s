<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Acordo da campanha de aniversário: quanto o fornecedor combinou investir.
 * Veio do Hiper Compras (SupplierReceivable).
 *
 * O saldo não é gravado: sai do valor menos o que as notas ligadas abateram,
 * as parcelas marcadas como recebidas e os pagamentos fora da nota que não
 * foram estornados (ver App\Support\Campanha\PosicaoDoAcordo).
 */
class CampanhaAcordo extends Model
{
    protected $table = 'campanha_acordos';

    protected $fillable = [
        'fornecedor', 'chave', 'cnpj', 'fornecedor_id', 'descricao', 'observacoes',
        'comprador_id', 'comprador_nome', 'lancado_por_id', 'lancado_por_nome',
        'valor', 'faturamento', 'vencimento', 'ativo', 'excluido_em',
        'importado_de', 'atendimento_id', 'created_at', 'updated_at',
    ];

    protected $casts = [
        'valor'       => 'float',
        'faturamento' => 'float',
        'vencimento'  => 'date:Y-m-d',
        'ativo'       => 'boolean',
        'excluido_em' => 'datetime',
    ];

    public function parcelas(): HasMany
    {
        return $this->hasMany(CampanhaAcordoParcela::class, 'acordo_id')->orderBy('ordem')->orderBy('id');
    }

    public function pagamentos(): HasMany
    {
        return $this->hasMany(CampanhaPagamento::class, 'acordo_id')->orderBy('id');
    }

    public function notas(): HasMany
    {
        return $this->hasMany(CampanhaNota::class, 'acordo_id');
    }

    public function comprador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'comprador_id');
    }

    /** Os que aparecem na lista (excluir é esconder). */
    public function scopeVisiveis(Builder $q): Builder
    {
        return $q->whereNull('excluido_em');
    }

    /** Os que podem receber nota ou pagamento. */
    public function scopeAbertos(Builder $q): Builder
    {
        return $q->whereNull('excluido_em')->where('ativo', true);
    }

    public function centavos(): int
    {
        return (int) round($this->valor * 100);
    }
}
