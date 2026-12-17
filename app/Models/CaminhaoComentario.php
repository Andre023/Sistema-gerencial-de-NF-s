<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Um comentário num caminhão da aba Caminhões (pedido de 17/12/2026), como o
 * texto livre da planilha de papel ("TEM TROCA", "ESPERANDO O BOLETO"...).
 *
 * O caminhão das notas não tem id fixo (é deduzido das notas), então o
 * comentário fica preso a uma nota dele (nota_id) e aparece na linha em que
 * essa nota estiver naquele dia. O do caminhão lançado à mão fica preso a ele
 * (caminhao_manual_id). Apagar só marca excluido_em.
 */
class CaminhaoComentario extends Model
{
    protected $table = 'caminhao_comentarios';

    protected $fillable = ['data', 'nota_id', 'caminhao_manual_id', 'user_id', 'autor', 'texto', 'excluido_em'];

    protected $casts = [
        'data'        => 'date',
        'excluido_em' => 'datetime',
    ];
}
