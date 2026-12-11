<?php

namespace App\Support\Solicitacoes;

use App\Models\SolicitacaoSetor;
use Illuminate\Validation\ValidationException;

/**
 * O tipo e a pessoa escolhidos para um pedido, conferidos contra as listas do
 * setor. Os mesmos para quem pede (formulário) e para o administrador que
 * corrige um pedido (Todas as solicitações).
 *
 * `$atual`: na correção, o que o pedido já tinha continua valendo mesmo que
 * tenha saído da lista do setor depois (para corrigir só a descrição de um
 * pedido antigo sem ser obrigado a trocar o tipo).
 */
class EscolhasDoPedido
{
    /**
     * Um dos tipos do setor, ou "outro" (sem tipo). Setor sem tipos: sem tipo.
     *
     * @return array{0: ?int, 1: ?string} o id e o nome do tipo
     */
    public static function tipo(SolicitacaoSetor $setor, mixed $valor, ?int $atual = null): array
    {
        $valor = is_scalar($valor) ? (string) $valor : null;
        $tipos = $setor->tipos()->where(fn ($q) => $q->where('ativo', true)->when($atual, fn ($a) => $a->orWhere('id', $atual)))->pluck('nome', 'id');
        if ($valor === 'outro' || $tipos->isEmpty()) {
            return [null, null];
        }
        if ($valor === null || $valor === '' || ! $tipos->has((int) $valor)) {
            throw ValidationException::withMessages(['tipo' => 'Escolha o tipo do pedido.']);
        }

        return [(int) $valor, $tipos[(int) $valor]];
    }

    /** Alguém da lista do setor, ou ninguém ("qualquer pessoa do setor"). */
    public static function pessoa(SolicitacaoSetor $setor, mixed $valor, ?int $atual = null): ?int
    {
        if ($valor === null || $valor === '' || $valor === 'qualquer') {
            return null;
        }
        if (is_scalar($valor) && $atual !== null && (int) $valor === $atual) {
            return $atual;
        }

        $pessoa = is_scalar($valor) ? $setor->pessoas()->where('ativo', true)->find((int) $valor) : null;
        if (! $pessoa) {
            throw ValidationException::withMessages(['pessoa_id' => 'Essa pessoa não está mais na lista do setor. Escolha de novo.']);
        }

        return $pessoa->id;
    }
}
