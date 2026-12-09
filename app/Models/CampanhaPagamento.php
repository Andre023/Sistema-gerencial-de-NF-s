<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Pagamento fora da nota fiscal (Pix, desconto em boleto, bonificação…).
 * Abate o saldo do acordo enquanto não for estornado. Estornar não apaga.
 */
class CampanhaPagamento extends Model
{
    protected $table = 'campanha_pagamentos';

    public const FORMAS = ['desconto_boleto', 'transferencia', 'pix', 'boleto', 'dinheiro', 'bonificacao', 'outro'];

    protected $fillable = [
        'uuid', 'acordo_id', 'parcela_id', 'valor', 'data', 'forma', 'numero_nota', 'observacao', 'lote',
        'registrado_por_id', 'registrado_por_nome', 'estornado_em', 'estornado_por_id', 'estornado_por_nome',
        'importado_de', 'created_at', 'updated_at',
    ];

    protected $casts = [
        'valor'        => 'float',
        'data'         => 'date:Y-m-d',
        'estornado_em' => 'datetime',
    ];

    public function centavos(): int
    {
        return (int) round($this->valor * 100);
    }
}
