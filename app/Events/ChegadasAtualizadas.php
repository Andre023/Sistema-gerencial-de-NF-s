<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Alguém mexeu na Fase 2 da tela de Chegadas (iniciou, terminou, desfez).
 *
 * Só avisa o dia: quem está com a tela aberta busca a lista de novo pelo
 * endereço leve (chegadas.dados). As mudanças da Fase 1 chegam pelo evento
 * das notas (NotaAtualizada, canal `notas`), que a tela também escuta.
 */
class ChegadasAtualizadas implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public string $data) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('chegadas')];
    }

    public function broadcastAs(): string
    {
        return 'ChegadasAtualizadas';
    }

    public function broadcastWith(): array
    {
        return ['data' => $this->data];
    }
}
