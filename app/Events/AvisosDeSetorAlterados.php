<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * O passo 5 de uma cotação mudou (item designado, fornecedor vinculado, data
 * de chegada) ou a planilha de compra mudou o fornecedor ou a quantidade de um
 * item: a tela de Notas recarrega os cards Padaria / Sushi / Restaurante, e
 * quem está na cotação recarrega o passo 5.
 *
 * Sem payload — cada tela busca o que precisa.
 */
class AvisosDeSetorAlterados implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public ?int $cotacaoId = null) {}

    public function broadcastOn(): array
    {
        $canais = [new PrivateChannel('notas')];

        if ($this->cotacaoId !== null) {
            $canais[] = new PresenceChannel('cotacao.' . $this->cotacaoId);
        }

        return $canais;
    }

    public function broadcastAs(): string
    {
        return 'AvisosDeSetorAlterados';
    }

    public function broadcastWith(): array
    {
        return ['cotacao' => $this->cotacaoId];
    }
}
