<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Um conferente da doca (Configurações › Conferentes).
 *
 * O "Iniciar recebimento" da tela de Chegadas escolhe daqui, só entre os
 * ativos. O recebimento guarda também o nome do momento, então renomear,
 * desativar ou apagar não muda o que já foi recebido.
 */
class ChegadaConferente extends Model
{
    protected $table = 'chegada_conferentes';

    protected $fillable = ['nome', 'ativo'];

    protected $casts = ['ativo' => 'boolean'];

    public function recebimentos(): HasMany
    {
        return $this->hasMany(ChegadaRecebimento::class, 'conferente_id');
    }

    /** Os ativos, em ordem alfabética, para os botões do "Iniciar recebimento". */
    public static function paraEscolher(): array
    {
        return static::query()->where('ativo', true)->orderBy('nome')->get(['id', 'nome'])
            ->map(fn(self $c) => ['id' => $c->id, 'nome' => $c->nome])
            ->all();
    }
}
