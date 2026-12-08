<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Nota fiscal da campanha de aniversário. O valor dela (o total impresso na
 * NF-e, ou a soma dos produtos quando ele não vem) abate o acordo ligado.
 */
class CampanhaNota extends Model
{
    protected $table = 'campanha_notas';

    protected $fillable = [
        'acordo_id', 'loja_id', 'fornecedor_id', 'fornecedor_nome', 'fornecedor_cnpj', 'cnpj_destinatario',
        'numero_nfe', 'data_compra', 'valor_produtos', 'valor_total_nota', 'valor_abatido', 'criado_por',
        'importado_de', 'created_at', 'updated_at',
    ];

    protected $casts = [
        'data_compra'      => 'date',
        'valor_produtos'   => 'float',
        'valor_total_nota' => 'float',
        'valor_abatido'    => 'float',
    ];

    public function itens(): HasMany
    {
        return $this->hasMany(CampanhaNotaItem::class, 'nota_id')->orderBy('ordem')->orderBy('id');
    }

    public function acordo(): BelongsTo
    {
        return $this->belongsTo(CampanhaAcordo::class, 'acordo_id');
    }

    public function loja(): BelongsTo
    {
        return $this->belongsTo(Loja::class, 'loja_id');
    }

    public function paraTela(): array
    {
        return [
            'id'                => $this->id,
            'numeroNFe'         => $this->numero_nfe ?? '',
            'fornecedor'        => $this->fornecedor_nome,
            'cnpjFornecedor'    => $this->fornecedor_cnpj,
            'cnpjDestinatario'  => $this->cnpj_destinatario,
            'dataCompra'        => $this->data_compra?->toDateString(),
            'lojaDestino'       => $this->loja_id,
            'lojaNome'          => $this->relationLoaded('loja') ? $this->loja?->nome : null,
            'acordoId'          => $this->acordo_id,
            'valorProdutos'     => $this->valor_produtos,
            'valorTotalNota'    => $this->valor_total_nota,
            'valorAbatido'      => $this->valor_abatido,
            'itens'             => $this->relationLoaded('itens') ? $this->itens->map(fn(CampanhaNotaItem $i) => [
                'descricao' => $i->descricao, 'quantidade' => $i->quantidade, 'custoUnitario' => $i->custo_unitario,
                'gtin' => $i->gtin, 'referenciaFornecedor' => $i->referencia_fornecedor,
            ])->all() : [],
        ];
    }
}
