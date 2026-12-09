<?php

namespace App\Support\Solicitacoes;

use App\Events\SolicitacaoAtualizada;
use App\Models\Solicitacao;
use Throwable;

/**
 * Avisa o setor, ao vivo, que a fila mudou. Se o tempo real estiver fora do ar,
 * o pedido NÃO se perde: ele já está gravado, e a tela do setor também confere
 * a fila sozinha de tempos em tempos.
 */
class AvisoDoSetor
{
    public static function emitir(Solicitacao $solicitacao, string $evento): void
    {
        try {
            event(new SolicitacaoAtualizada($solicitacao->setor_id, $evento, $solicitacao->id));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
