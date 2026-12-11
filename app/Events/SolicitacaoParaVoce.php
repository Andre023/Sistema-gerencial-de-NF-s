<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Pedido novo para quem está na lista de um setor e tem a conta ligada a ela:
 * vai para o canal pessoal de cada conta (`usuario.{id}`), que a tela já
 * escuta. Leva só o número do pedido; a tela busca o resto (ver AvisosDaConta).
 */
class SolicitacaoParaVoce implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /** @param list<int> $contas */
    public function __construct(public array $contas, public int $solicitacaoId) {}

    public function broadcastOn(): array
    {
        return array_map(fn (int $id) => new PrivateChannel('usuario.' . $id), $this->contas);
    }

    public function broadcastAs(): string
    {
        return 'SolicitacaoParaVoce';
    }

    public function broadcastWith(): array
    {
        return ['id' => $this->solicitacaoId];
    }
}
