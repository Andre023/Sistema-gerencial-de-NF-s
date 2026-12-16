<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * O recebimento de um caminhão (Fase 2 da tela de Chegadas).
 *
 * Nasce quando alguém do recebimento aperta "Iniciar recebimento" numa linha
 * azul (todas as notas liberadas) e termina em "Marcar como recebida". As
 * notas do caminhão ficam em ChegadaRecebimentoNota.
 */
class ChegadaRecebimento extends Model
{
    protected $table = 'chegada_recebimentos';

    protected $fillable = ['data', 'iniciado_em', 'iniciado_por', 'conferente_id', 'conferente', 'recebido_em', 'recebido_por'];

    protected $casts = [
        'data'        => 'date',
        'iniciado_em' => 'datetime',
        'recebido_em' => 'datetime',
    ];

    public function notas(): HasMany
    {
        return $this->hasMany(ChegadaRecebimentoNota::class, 'recebimento_id');
    }

    public function iniciadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'iniciado_por');
    }

    public function recebidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recebido_por');
    }
}
