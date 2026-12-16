<?php

namespace App\Support\Solicitacoes;

use App\Events\SolicitacaoPronta;
use App\Models\Solicitacao;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * O aviso para QUEM PEDIU quando o setor marca o pedido como resolvido
 * (pedido do Samuell, 16/12/2026). Vale para quem pediu com a conta do sistema
 * aberta: o cartão verde na tela, o som e o aviso do Windows, em qualquer tela.
 *
 * A marca de "até onde esta tela já sabe" é o número da linha "resolvida" no
 * histórico do pedido (solicitacao_eventos): pedido reaberto e resolvido de
 * novo avisa de novo. Pedido que foi reaberto depois de resolvido não avisa.
 * O que ficou pronto com o sistema fechado avisa ao abrir, até DIAS depois.
 *
 * Quem pediu sem conta vê na página do pedido (/acompanhar/…), que se
 * atualiza sozinha enquanto está aberta.
 */
class AvisosDePronto
{
    /** O navegador que ficou fechado mais que isto não recebe o aviso do que ficou pronto antes. */
    public const DIAS = 3;

    /**
     * Os pedidos desta conta resolvidos depois do último que a tela conhecia.
     * Sem `depois`, a tela acabou de abrir e só quer saber de onde partir.
     * `esperando`: a conta ainda tem pedido em aberto — a tela só confere de
     * tempos em tempos enquanto tiver.
     */
    public static function avisos(User $user, ?int $depois): array
    {
        $resolvidos = DB::table('solicitacao_eventos as e')
            ->join('solicitacoes as s', 's.id', '=', 'e.solicitacao_id')
            ->where('s.solicitante_user_id', $user->id)
            ->where('e.tipo', 'resolvida');

        $prontas = $depois === null ? collect() : (clone $resolvidos)
            ->where('e.id', '>', $depois)
            ->where('e.created_at', '>=', now()->subDays(self::DIAS))
            ->where('s.status', Solicitacao::RESOLVIDA)
            ->orderBy('e.id')->limit(10)
            ->pluck('e.solicitacao_id', 'e.id');

        $pedidos = $prontas->isEmpty() ? collect() : Solicitacao::with(['setor:id,nome', 'detalhe', 'lojas'])
            ->whereIn('id', $prontas->values()->unique())->get()->keyBy('id');

        return [
            'ultimaId'  => (int) (clone $resolvidos)->max('e.id'),
            'esperando' => Solicitacao::where('solicitante_user_id', $user->id)
                ->whereIn('status', [Solicitacao::ABERTA, Solicitacao::EM_ANDAMENTO])->exists(),
            'prontas'   => $prontas->map(fn (int $solicitacaoId, int $eventoId) => isset($pedidos[$solicitacaoId])
                    ? self::paraAviso($pedidos[$solicitacaoId], $eventoId)
                    : null)
                ->filter()->values()->all(),
        ];
    }

    /** O cartão: o que quem pediu já vê na página do pedido (nunca quem fez). */
    private static function paraAviso(Solicitacao $s, int $eventoId): array
    {
        return [
            'id'       => $eventoId,
            'codigo'   => $s->codigo,
            'setor'    => $s->setor?->nome,
            'tipo'     => $s->tipo,
            'resumo'   => Str::limit(preg_replace('/\s+/u', ' ', (string) $s->descricao), 120),
            'resposta' => $s->resposta === null ? null : Str::limit($s->resposta, 200),
            'lojas'    => $s->lojas?->texto(),
            'link'     => route('solicitacoes.publico.acompanhar', $s->codigo),
        ];
    }

    /**
     * Avisa ao vivo a conta de quem pediu. Ninguém é avisado da própria ação
     * (quem resolveu com a mesma conta aberta). Fora do ar, nada se perde: a
     * tela também confere ao abrir e de tempos em tempos.
     */
    public static function emitir(Solicitacao $solicitacao, ?int $quemResolveu): void
    {
        $conta = $solicitacao->solicitante_user_id;
        if ($conta === null || (int) $conta === $quemResolveu) {
            return;
        }

        try {
            event(new SolicitacaoPronta((int) $conta, $solicitacao->id));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
