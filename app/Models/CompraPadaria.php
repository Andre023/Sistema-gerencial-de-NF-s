<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Nota de compra da Padaria (veio do Hiper Compras: Purchase da área padaria).
 *
 * `valor_total` é a soma de quantidade × custo dos itens, recalculada a cada
 * gravação. O fornecedor aponta para o cadastro da fila de notas e guarda o
 * nome e o CNPJ como vieram na nota.
 */
class CompraPadaria extends Model
{
    protected $table = 'padaria_compras';

    public const TIPOS = ['Para venda', 'Bonificação', 'Uso e consumo', 'Ativo imobilizado', 'Outros'];

    protected $fillable = [
        'loja_id', 'tipo_compra', 'fornecedor_id', 'fornecedor_nome', 'fornecedor_cnpj',
        'cnpj_destinatario', 'numero_nfe', 'data_compra', 'valor_total', 'criado_por', 'importado_de',
        'created_at', 'updated_at',
    ];

    protected $casts = [
        'data_compra' => 'date',
        'valor_total' => 'float',
    ];

    public function itens(): HasMany
    {
        return $this->hasMany(CompraPadariaItem::class, 'compra_id')->orderBy('ordem')->orderBy('id');
    }

    public function loja(): BelongsTo
    {
        return $this->belongsTo(Loja::class);
    }

    public function fornecedor(): BelongsTo
    {
        return $this->belongsTo(Fornecedor::class);
    }

    public function paraTela(): array
    {
        return [
            'id'               => $this->id,
            'numeroNFe'        => $this->numero_nfe ?? '',
            'fornecedor'       => $this->fornecedor_nome,
            'fornecedorId'     => $this->fornecedor_id,
            'cnpjFornecedor'   => $this->fornecedor_cnpj,
            'cnpjDestinatario' => $this->cnpj_destinatario,
            'dataCompra'       => $this->data_compra?->toDateString(),
            'tipoCompra'       => $this->tipo_compra,
            'lojaDestino'      => $this->loja_id,
            'lojaNome'         => $this->relationLoaded('loja') ? $this->loja?->nome : null,
            'custoTotalCompra' => $this->valor_total,
            'itens'            => $this->relationLoaded('itens') ? $this->itens->map->paraTela()->values() : [],
        ];
    }
}
