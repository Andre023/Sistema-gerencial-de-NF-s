<?php

namespace App\Support\Solicitacoes;

use App\Events\SolicitacaoParaVoce;
use App\Models\Solicitacao;
use App\Models\SolicitacaoPessoaConta;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Os pedidos que chegam na tela da CONTA de quem está na lista de um setor
 * (a pessoa ligada à conta em Ajustes do setor, ou em Configurações › Pessoas
 * dos setores). Sem precisar da senha do setor, a pessoa vê:
 *
 *   • os pedidos em que quem pediu a escolheu ("Para: Maria");
 *   • os pedidos para o setor em que ninguém foi escolhido.
 *
 * Pedido em que quem pediu escolheu OUTRA pessoa não aparece para ela: vai
 * para a escolhida (e para a fila do setor, que vê tudo).
 */
class AvisosDaConta
{
    /**
     * Onde a conta está: a pessoa da lista e o setor. Só conta pessoa e setor
     * ativos (quem sai da lista já solta a conta).
     *
     * @return array{pessoaId: int, setorId: int, setorNome: string}|null
     */
    public static function resumo(?User $user): ?array
    {
        if (! $user) {
            return null;
        }

        $vinculo = SolicitacaoPessoaConta::with('pessoa.setor:id,nome,ativo')
            ->where('user_id', $user->id)
            ->whereHas('pessoa', fn ($q) => $q->where('ativo', true)->whereHas('setor', fn ($s) => $s->where('ativo', true)))
            ->first();

        return $vinculo ? [
            'pessoaId'  => $vinculo->pessoa->id,
            'setorId'   => $vinculo->pessoa->setor_id,
            'setorNome' => $vinculo->pessoa->setor->nome,
        ] : null;
    }

    /** Os pedidos que a conta vê: escolhida por quem pediu, ou ninguém escolhido. */
    public static function consulta(array $resumo): Builder
    {
        return Solicitacao::query()
            ->where('setor_id', $resumo['setorId'])
            ->where(fn (Builder $q) => $q
                ->whereHas('detalhe', fn (Builder $d) => $d->where('pessoa_id', $resumo['pessoaId']))
                ->orWhereDoesntHave('detalhe', fn (Builder $d) => $d->whereNotNull('pessoa_id')));
    }

    /**
     * Para os avisos: os pedidos novos depois do último que a tela conhecia.
     * Sem `depois`, a tela acabou de abrir e só quer saber de onde partir.
     */
    public static function avisos(User $user, ?int $depois): array
    {
        $resumo = self::resumo($user);
        if (! $resumo) {
            return ['setor' => null, 'ultimaId' => 0, 'novas' => []];
        }

        $novas = $depois === null ? collect() : self::consulta($resumo)
            ->with('detalhe.pessoa:id,nome')
            ->where('id', '>', $depois)->where('status', Solicitacao::ABERTA)
            ->orderBy('id')->limit(10)->get()
            ->map(fn (Solicitacao $s) => $s->paraAviso() + ['paraVoce' => $s->detalhe?->pessoa_id === $resumo['pessoaId']]);

        return [
            'setor'    => $resumo['setorNome'],
            'ultimaId' => (int) Solicitacao::where('setor_id', $resumo['setorId'])->max('id'),
            'novas'    => $novas->values()->all(),
        ];
    }

    /** "Pedidos para você" na tela de Solicitações: o que está em aberto, urgente primeiro. */
    public static function emAberto(User $user): ?array
    {
        $resumo = self::resumo($user);
        if (! $resumo) {
            return null;
        }

        $pedidos = self::consulta($resumo)
            ->with(['setor:id,nome,slug', 'pessoa:id,nome', 'detalhe.pessoa:id,nome'])
            ->whereIn('status', [Solicitacao::ABERTA, Solicitacao::EM_ANDAMENTO])
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [Solicitacao::ABERTA])
            ->orderByRaw(Solicitacao::ordemDaPrioridade())
            ->orderBy('id')
            ->limit(30)->get()
            ->map(fn (Solicitacao $s) => [
                ...$s->paraPublico(),
                'paraVoce' => $s->detalhe?->pessoa_id === $resumo['pessoaId'],
                'fazendo'  => $s->pessoa?->nome,
            ]);

        return ['setor' => $resumo['setorNome'], 'pedidos' => $pedidos->values()->all()];
    }

    /**
     * Quem recebe o aviso de um pedido novo: a conta da pessoa escolhida ou,
     * sem ninguém escolhido, as contas de todos da lista do setor.
     *
     * @return list<int>
     */
    public static function contasDoPedido(Solicitacao $solicitacao): array
    {
        $escolhida = $solicitacao->detalhe?->pessoa_id;

        return SolicitacaoPessoaConta::query()
            ->whereNotNull('user_id')
            ->whereHas('pessoa', fn ($q) => $q->where('ativo', true)->where('setor_id', $solicitacao->setor_id)
                ->when($escolhida, fn ($e) => $e->whereKey($escolhida)))
            ->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** Avisa ao vivo. Fora do ar, nada se perde: a tela também confere de tempos em tempos. */
    public static function emitir(Solicitacao $solicitacao): void
    {
        try {
            $contas = self::contasDoPedido($solicitacao);
            if ($contas !== []) {
                event(new SolicitacaoParaVoce($contas, $solicitacao->id));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
