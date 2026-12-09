<?php

namespace App\Models;

use App\Support\Padaria\ProdutoPadaria;
use Illuminate\Database\Eloquent\Model;

/** Item de uma nota da Padaria. A identidade do produto é calculada ao gravar. */
class CompraPadariaItem extends Model
{
    protected $table = 'padaria_compra_itens';

    public $timestamps = false;

    protected $fillable = ['compra_id', 'ordem', 'descricao', 'quantidade', 'custo_unitario', 'gtin', 'referencia_fornecedor', 'produto_chave', 'produto_gtin'];

    protected $casts = [
        'quantidade'     => 'float',
        'custo_unitario' => 'float',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $item) {
            $item->produto_chave = ProdutoPadaria::chave($item->descricao);
            $item->produto_gtin = ProdutoPadaria::gtin($item->gtin);
        });
    }

    public function paraTela(): array
    {
        return [
            'id'                   => $this->id,
            'descricao'            => $this->descricao,
            'quantidade'           => $this->quantidade,
            'custoUnitario'        => $this->custo_unitario,
            'gtin'                 => $this->gtin,
            'referenciaFornecedor' => $this->referencia_fornecedor,
        ];
    }
}
