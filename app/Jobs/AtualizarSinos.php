<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Notificador;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Broadcast;

/**
 * Empurra o estado novo do sino para um GRUPO de pessoas, de uma vez.
 *
 * ── Por que existe ─────────────────────────────────────────────────────────
 * Cada ação numa nota (abrir card, corrigir, liberar) avisa um setor inteiro, e
 * o Notificador passa pela mesma pessoa mais de uma vez no mesmo pedido —
 * encerra um aviso, cria outro, recalcula a doca, recalcula a regra. Cada
 * passagem virava um job próprio: medido em produção em 17/11/2026, eram cerca
 * de 10 jobs por ação, de 100 a 490 ms cada, cada um com a sua chamada HTTP ao
 * Reverb. Numa VM com a CPU estrangulada, isso disputava processador com as
 * telas de quem estava trabalhando.
 *
 * Agora é UM job por ação: cada pessoa aparece uma vez só, e os sinos de todo
 * mundo seguem numa única chamada ao Reverb (a API de lote do Pusher).
 *
 * O que o navegador recebe não mudou: o mesmo evento `NotificacoesAtualizadas`,
 * no mesmo canal privado, com o mesmo estado inteiro do sino.
 */
class AtualizarSinos implements ShouldQueue
{
    use Queueable;

    /** A API de lote do Pusher aceita no máximo 10 eventos por chamada. */
    private const POR_CHAMADA = 10;

    /**
     * O que sobra do pedido HTTP além do corpo: a linha com a assinatura na URL
     * e os cabeçalhos. Medido, fica perto de 500 bytes; a folga cobre o resto.
     */
    private const FOLGA_DO_PEDIDO = 2_000;

    /** @param array<int,int> $userIds */
    public function __construct(public array $userIds) {}

    public function handle(): void
    {
        $eventos = [];

        foreach (User::whereIn('id', $this->userIds)->get() as $user) {
            $eventos[] = [
                'channel' => 'private-usuario.' . $user->id,
                'name'    => 'NotificacoesAtualizadas',
                // Montado AGORA, no worker: é o estado mais novo, mesmo que
                // outra ação tenha mexido no sino entre o pedido e este job.
                'data'    => Notificador::paraUsuario($user),
            ];
        }

        if (! $eventos) {
            return;
        }

        $transmissor = Broadcast::connection();

        // Reverb fala o protocolo do Pusher: os sinos seguem em poucas chamadas.
        if ($transmissor instanceof PusherBroadcaster) {
            foreach (self::lotes($eventos, self::limiteDoCorpo()) as $lote) {
                // Um lote recusado não pode levar os outros junto: cada um segue
                // sozinho, e o erro fica no log para alguém ver.
                try {
                    $transmissor->getPusher()->triggerBatch($lote);
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            return;
        }

        // Qualquer outro transmissor (log, null nos testes): um por vez, pelo
        // contrato comum a todos.
        foreach ($eventos as $e) {
            $transmissor->broadcast(
                [new PrivateChannel(substr($e['channel'], strlen('private-')))],
                $e['name'],
                $e['data'],
            );
        }
    }

    /**
     * O Reverb recusa (413 "Payload too large") o pedido HTTP maior que o seu
     * max_request_size, 10.000 bytes por padrão. O sino de uma pessoa chega a
     * uns 5.000 bytes, e lotes de 10 pessoas passavam disso: o lote inteiro era
     * recusado, ninguém nele recebia o sino ao vivo, e o job falhava (14/12/2026:
     * mais de 1.700 erros no log num dia).
     */
    public static function limiteDoCorpo(): int
    {
        $maximo = (int) config('reverb.servers.reverb.max_request_size', 10_000);

        return max(1_000, $maximo - self::FOLGA_DO_PEDIDO);
    }

    /**
     * Junta os eventos em lotes de no máximo 10, cujo corpo cabe no limite.
     * Um sino que sozinho não cabe vai com a lista encurtada (o contador fica
     * certo; a lista inteira volta na próxima tela que a pessoa abrir).
     *
     * @param  array<int,array{channel:string,name:string,data:array}>  $eventos
     * @return array<int,array<int,array{channel:string,name:string,data:array}>>
     */
    public static function lotes(array $eventos, int $limite): array
    {
        $vazio = strlen('{"batch":[]}');
        $lotes = [];
        $lote = [];
        $tamanho = $vazio;

        foreach ($eventos as $evento) {
            $evento = self::encurtar($evento, $limite - $vazio);
            $peso = self::tamanho($evento) + 1; // a vírgula entre eventos

            if ($lote && (count($lote) >= self::POR_CHAMADA || $tamanho + $peso > $limite)) {
                $lotes[] = $lote;
                $lote = [];
                $tamanho = $vazio;
            }

            $lote[] = $evento;
            $tamanho += $peso;
        }

        if ($lote) {
            $lotes[] = $lote;
        }

        return $lotes;
    }

    /** Tira os avisos mais antigos da lista até o evento caber no limite. */
    private static function encurtar(array $evento, int $limite): array
    {
        while (self::tamanho($evento) > $limite && ! empty($evento['data']['itens'])) {
            array_pop($evento['data']['itens']);
        }

        return $evento;
    }

    /** Quanto o evento ocupa no corpo, codificado como o Pusher codifica. */
    private static function tamanho(array $evento): int
    {
        return strlen(json_encode([
            'name'    => $evento['name'],
            'data'    => json_encode($evento['data']),
            'channel' => $evento['channel'],
        ]));
    }
}
