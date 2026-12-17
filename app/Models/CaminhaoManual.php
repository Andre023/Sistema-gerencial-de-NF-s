<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um caminhão lançado à mão na aba Caminhões (sem nota), pedido de 17/12/2026.
 *
 * Entra como "aguardando recebimento" e segue a Fase 2 de sempre: "Iniciar
 * recebimento" cria o ChegadaRecebimento e guarda o id em recebimento_id.
 * Excluir só marca excluido_em (nada se apaga).
 */
class CaminhaoManual extends Model
{
    protected $table = 'caminhoes_manuais';

    protected $fillable = [
        'data', 'chegou_em', 'fornecedor_id', 'fornecedor', 'lojas', 'observacao',
        'lancado_por', 'recebimento_id', 'excluido_em', 'excluido_por',
    ];

    protected $casts = [
        'data'        => 'date',
        'chegou_em'   => 'datetime',
        'lojas'       => 'array',
        'excluido_em' => 'datetime',
    ];

    public function lancadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lancado_por');
    }

    public function recebimento(): BelongsTo
    {
        return $this->belongsTo(ChegadaRecebimento::class, 'recebimento_id');
    }

    /** @return list<int> as lojas, em ordem e sem repetição. */
    public function lojasEmOrdem(): array
    {
        $lojas = array_values(array_unique(array_map('intval', $this->lojas ?? [])));
        sort($lojas);

        return $lojas;
    }
}
