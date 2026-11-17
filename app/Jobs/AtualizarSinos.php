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

        // Reverb fala o protocolo do Pusher: todos os sinos numa chamada só.
        if ($transmissor instanceof PusherBroadcaster) {
            foreach (array_chunk($eventos, self::POR_CHAMADA) as $lote) {
                $transmissor->getPusher()->triggerBatch($lote);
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
}
