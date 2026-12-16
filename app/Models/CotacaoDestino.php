<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um item da planilha de compra que vai para a Padaria, o Sushi, o
 * Restaurante, o Açougue… — o passo 5 da cotação. As opções são cadastradas
 * em Configurações › Destinos da cotação (CotacaoDestinoOpcao); `destino` é o
 * slug da opção.
 *
 * Só a loja e a chave do produto: descrição, fornecedor e quantidade vêm da
 * planilha de compra na hora (ver AvisosDeSetor).
 */
class CotacaoDestino extends Model
{
    protected $table = 'cotacao_destinos';

    protected $fillable = ['cotacao_id', 'destino', 'loja', 'chave', 'criado_por'];

    public function cotacao(): BelongsTo
    {
        return $this->belongsTo(Cotacao::class);
    }
}
