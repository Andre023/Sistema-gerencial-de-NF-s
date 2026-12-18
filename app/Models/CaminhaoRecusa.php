<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * "Recusado / recolhido" marcado na aba Caminhões (pedido de 18/12/2026).
 *
 * Marca só o caminhão: a nota na tela de Notas não muda. O caminhão das notas
 * não tem id fixo, então a marca fica em cada nota dele (uma linha por nota,
 * todas com o mesmo `marcacao`); o caminhão lançado à mão, nele. Vale para o
 * caminhão que chegou ANTES da marca (a nota lançada de novo outro dia é
 * outro caminhão). "Desfazer" só preenche desfeita_em.
 */
class CaminhaoRecusa extends Model
{
    protected $table = 'caminhao_recusas';

    protected $fillable = [
        'marcacao', 'data', 'nota_id', 'caminhao_manual_id', 'motivo',
        'user_id', 'autor', 'desfeita_em', 'desfeita_por',
    ];

    protected $casts = [
        'data'        => 'date',
        'desfeita_em' => 'datetime',
    ];
}
