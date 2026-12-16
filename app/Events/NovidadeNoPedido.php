<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Um pedido que esta conta fez mudou (alguém começou a fazer, ficou pronto,
 * foi recusado, voltou para a fila...): vai para o canal pessoal da conta
 * (`usuario.{id}`, que a tela já escuta). Leva só o número do pedido; a tela
 * busca o resto (ver NovidadesDoPedido).
 */
class NovidadeNoPedido implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $conta, public int $solicitacaoId) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('usuario.' . $this->conta)];
    }

    public function broadcastAs(): string
    {
        return 'NovidadeNoPedido';
    }

    public function broadcastWith(): array
    {
        return ['id' => $this->solicitacaoId];
    }
}
