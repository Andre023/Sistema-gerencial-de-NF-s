<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Transferência de mercadoria entre lojas (Padaria, veio do Hiper Compras). */
class TransferenciaPadaria extends Model
{
    protected $table = 'padaria_transferencias';

    protected $fillable = ['loja_origem_id', 'loja_destino_id', 'data_transferencia', 'observacao', 'criado_por', 'importado_de', 'created_at', 'updated_at'];

    protected $casts = ['data_transferencia' => 'date'];

    public function itens(): HasMany
    {
        return $this->hasMany(TransferenciaPadariaItem::class, 'transferencia_id')->orderBy('ordem')->orderBy('id');
    }

    public function origem(): BelongsTo
    {
        return $this->belongsTo(Loja::class, 'loja_origem_id');
    }

    public function destino(): BelongsTo
    {
        return $this->belongsTo(Loja::class, 'loja_destino_id');
    }

    public function paraTela(): array
    {
        return [
            'id'                => $this->id,
            'origem'            => $this->loja_origem_id,
            'origemNome'        => $this->origem?->nome,
            'destino'           => $this->loja_destino_id,
            'destinoNome'       => $this->destino?->nome,
            'dataTransferencia' => $this->data_transferencia?->toDateString(),
            'observacao'        => $this->observacao ?? '',
            'itens'             => $this->itens->map(fn(TransferenciaPadariaItem $i) => [
                'descricao' => $i->descricao, 'quantidade' => $i->quantidade, 'gtin' => $i->gtin,
            ])->values(),
        ];
    }
}
