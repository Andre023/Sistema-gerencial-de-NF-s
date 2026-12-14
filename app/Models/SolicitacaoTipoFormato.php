<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * O formato fixo da descrição de um tipo de pedido (hoje só o do ERP, ver
 * FormatoDoErp). Uma linha por tipo; tipo sem linha aqui é texto livre.
 */
class SolicitacaoTipoFormato extends Model
{
    protected $table = 'solicitacao_tipo_formatos';

    protected $fillable = ['tipo_id', 'formato'];

    public function tipo(): BelongsTo
    {
        return $this->belongsTo(SolicitacaoTipo::class, 'tipo_id');
    }
}
