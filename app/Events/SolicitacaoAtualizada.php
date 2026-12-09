<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Algo mudou na fila de um setor (pedido novo, alguém assumiu, resolveu…).
 * Vai só para o canal do setor; a tela busca o resto (avisos do setor).
 */
class SolicitacaoAtualizada implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $setorId, public string $evento, public int $solicitacaoId) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('solicitacoes.setor.' . $this->setorId)];
    }

    public function broadcastAs(): string
    {
        return 'SolicitacaoAtualizada';
    }

    public function broadcastWith(): array
    {
        return ['evento' => $this->evento, 'id' => $this->solicitacaoId];
    }
}
