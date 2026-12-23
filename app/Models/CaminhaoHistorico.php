<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma ação feita na aba Caminhões (Caminhões › Histórico, só o admin vê).
 * Ver HistoricoDosCaminhoes. Só se cria: nada aqui é editado nem apagado.
 */
class CaminhaoHistorico extends Model
{
    protected $table = 'caminhao_historico';

    protected $fillable = [
        'acao', 'data', 'ref', 'fornecedor', 'lojas', 'notas', 'detalhe',
        'user_id', 'autor', 'reconstituido', 'created_at', 'updated_at',
    ];

    protected $casts = [
        'data'          => 'date',
        'lojas'         => 'array',
        'notas'         => 'array',
        'reconstituido' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
