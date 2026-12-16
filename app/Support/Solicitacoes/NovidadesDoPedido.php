<?php

namespace App\Support\Solicitacoes;

use App\Events\NovidadeNoPedido;
use App\Models\Solicitacao;
use App\Models\SolicitacaoComentario;
use App\Models\SolicitacaoEvento;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * O aviso para QUEM PEDIU a cada mudança no pedido (pedido do Samuell,
 * 16/12/2026; antes avisava só o "pronto"): alguém do setor começou a fazer,
 * passou para outra pessoa, voltou para a fila, ficou pronto, foi recusado,
 * foi reaberto ou o administrador corrigiu. Vale para quem pediu com a conta
 * do sistema aberta: o cartão na tela, o som e o aviso do Windows, em qualquer
 * tela. Quem está fazendo e quem corrigiu nunca vão para quem pediu.
 *
 * A marca de "até onde esta tela já sabe" é o número da linha no histórico do
 * pedido (solicitacao_eventos). Várias mudanças no mesmo pedido desde a última
 * conferência viram um cartão só, com a mais recente: o cartão conta em que pé
 * o pedido está agora. O que mudou com o sistema fechado avisa ao abrir, até
 * DIAS depois.
 *
 * Quem pediu sem conta vê na página do pedido (/acompanhar/…), que se
 * atualiza sozinha enquanto está aberta.
 *
 * O comentário do setor ou do administrador no pedido também avisa (a linha
 * "comentario" do histórico; ver ConversaDoPedido): o cartão traz o texto,
 * com o nome do setor, nunca o de quem escreveu.
 */
class NovidadesDoPedido
{
    /** O navegador que ficou fechado mais que isto não recebe o aviso do que mudou antes. */
    public const DIAS = 3;

    /** No máximo tantos pedidos por conferência (a tela mostra 4 cartões). */
    public const MAXIMO = 10;

    /** As mudanças que avisam quem pediu: tudo o que o setor ou o administrador faz no pedido, e o que escrevem nele. */
    public const EVENTOS = ['assumida', 'trocou', 'devolvida', 'resolvida', 'recusada', 'reaberta', 'editada', 'comentario'];

    /**
     * Os pedidos desta conta que mudaram depois da última mudança que a tela
     * conhecia, do mais recente. Sem `depois`, a tela acabou de abrir e só
     * quer saber de onde partir. `esperando`: a conta ainda tem pedido em
     * aberto — a tela só confere de tempos em tempos enquanto tiver.
     */
    public static function novidades(User $user, ?int $depois): array
    {
        $doUsuario = DB::table('solicitacao_eventos as e')
            ->join('solicitacoes as s', 's.id', '=', 'e.solicitacao_id')
            ->where('s.solicitante_user_id', $user->id)
            ->whereIn('e.tipo', self::EVENTOS);

        return [
            'ultimaId'  => (int) (clone $doUsuario)->max('e.id'),
            'esperando' => Solicitacao::where('solicitante_user_id', $user->id)
                ->whereIn('status', [Solicitacao::ABERTA, Solicitacao::EM_ANDAMENTO])->exists(),
            'novidades' => $depois === null ? [] : self::desde($user, clone $doUsuario, $depois),
        ];
    }

    /**
     * Telas abertas antes desta versão, que só conheciam o "pedido pronto":
     * os resolvidos, no formato de antes (some quando ninguém mais tiver a
     * tela antiga aberta; a próxima troca de tela já carrega a nova).
     */
    public static function prontas(User $user, ?int $depois): array
    {
        $tudo = self::novidades($user, $depois);

        return [
            'ultimaId'  => $tudo['ultimaId'],
            'esperando' => $tudo['esperando'],
            'prontas'   => array_values(array_filter($tudo['novidades'], fn (array $n) => $n['evento'] === 'resolvida')),
        ];
    }

    /** A mudança mais recente de cada pedido, depois da marca. */
    private static function desde(User $user, \Illuminate\Database\Query\Builder $doUsuario, int $depois): array
    {
        // Quem pediu ao próprio setor e fez com a conta ligada: não avisa a si mesmo.
        $eu = AvisosDaConta::resumo($user)['pessoaId'] ?? null;

        $ids = $doUsuario
            ->where('e.id', '>', $depois)
            ->where('e.created_at', '>=', now()->subDays(self::DIAS))
            ->when($eu, fn ($q) => $q->where(fn ($q) => $q->whereNull('e.pessoa_id')->orWhere('e.pessoa_id', '!=', $eu)))
            ->groupBy('e.solicitacao_id')
            ->selectRaw('max(e.id) as ultima')
            ->orderByRaw('max(e.id) desc')
            ->limit(self::MAXIMO)
            ->pluck('ultima');

        if ($ids->isEmpty()) {
            return [];
        }

        $eventos = SolicitacaoEvento::whereIn('id', $ids)->orderByDesc('id')->get(['id', 'solicitacao_id', 'tipo', 'texto']);
        $pedidos = Solicitacao::with(['setor:id,nome', 'lojas'])
            ->whereIn('id', $eventos->pluck('solicitacao_id')->unique())->get()->keyBy('id');

        return $eventos
            ->map(fn (SolicitacaoEvento $e) => isset($pedidos[$e->solicitacao_id]) ? self::paraAviso($pedidos[$e->solicitacao_id], $e) : null)
            ->filter()->values()->all();
    }

    /** O cartão: o que quem pediu já vê na página do pedido (nunca quem fez nem quem corrigiu). */
    private static function paraAviso(Solicitacao $s, SolicitacaoEvento $e): array
    {
        return [
            'id'       => (int) $e->id,
            'evento'   => $e->tipo,
            'status'   => $s->status,
            'codigo'   => $s->codigo,
            'setor'    => $s->setor?->nome,
            'tipo'     => $s->tipo,
            'resumo'   => Str::limit(preg_replace('/\s+/u', ' ', (string) $s->descricao), 120),
            // Como na página do pedido: a resposta do setor só com o pedido terminado.
            'resposta' => $s->concluida() && $s->resposta !== null ? Str::limit($s->resposta, 200) : null,
            'mudou'    => $e->tipo === 'editada' ? self::oQueMudou($e->texto) : null,
            'comentario' => $e->tipo === 'comentario' ? self::oComentario($s) : null,
            'lojas'    => $s->lojas?->texto(),
            'link'     => $e->tipo === 'comentario'
                ? route('solicitacoes.publico.acompanhar', ['codigo' => $s->codigo, 'comentar' => 1])
                : route('solicitacoes.publico.acompanhar', $s->codigo),
        ];
    }

    /** O último comentário do setor ou do administrador, como quem pediu vê (com o nome do setor). */
    private static function oComentario(Solicitacao $s): ?array
    {
        $c = SolicitacaoComentario::where('solicitacao_id', $s->id)
            ->where('lado', '!=', SolicitacaoComentario::QUEM_PEDIU)->orderByDesc('id')->first();
        if (! $c) {
            return null;
        }
        $tela = $c->paraTela('publica', $s->setor?->nome);

        return ['lado' => $tela['lado'], 'nome' => $tela['nome'], 'texto' => Str::limit($c->texto, 200)];
    }

    /** "Fulano mudou: tipo, prioridade." vira "tipo, prioridade": o nome de quem corrigiu fica de fora. */
    private static function oQueMudou(?string $texto): ?string
    {
        return preg_match('/mudou: (.+?)\.?$/u', (string) $texto, $m) ? $m[1] : null;
    }

    /**
     * Avisa ao vivo a conta de quem pediu. Ninguém é avisado da própria ação
     * (quem mudou com a mesma conta aberta). Fora do ar, nada se perde: a
     * tela também confere ao abrir e de tempos em tempos.
     */
    public static function emitir(Solicitacao $solicitacao, ?int $quemMudou): void
    {
        $conta = $solicitacao->solicitante_user_id;
        if ($conta === null || (int) $conta === $quemMudou) {
            return;
        }

        try {
            event(new NovidadeNoPedido((int) $conta, $solicitacao->id));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
